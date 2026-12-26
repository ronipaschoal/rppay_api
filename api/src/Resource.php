<?php

declare(strict_types=1);

namespace RpPay;

/**
 * CRUD de uma tabela ordenada por `position`, com flag `active`, e com
 * rascunho: as colunas da tabela são a versão PUBLICADA (a que o app lê) e o
 * que o admin cria, edita, exclui ou reordena fica em `item_drafts` até ser
 * publicado, item a item. Cada subclasse define as colunas, a validação e o
 * formato JSON.
 *
 * Estados de um item (`status` no admin):
 *   published  sem alterações pendentes
 *   new        criado no admin e ainda não publicado (o app não vê)
 *   modified   publicado, com alterações pendentes
 *   deleted    exclusão pendente (o app ainda vê o publicado)
 */
abstract class Resource
{
    private const STATUSES = ['new', 'modified', 'deleted'];

    public function __construct(
        protected readonly \PDO $db,
        private readonly ?PreviewTokens $previewTokens = null,
    ) {
    }

    abstract protected function table(): string;

    /**
     * Colunas de conteúdo do item (as que [validate] devolve), sem id,
     * position e active.
     *
     * @return list<string>
     */
    abstract protected function columns(): array;

    /**
     * Valida o corpo de criação/edição e devolve as colunas a gravar
     * (sem id, position e active). Lança HttpException 422 com os erros.
     *
     * @return array<string, mixed>
     */
    abstract protected function validate(array $data): array;

    /** Formato público (o que o app lê): sem id, position e active. */
    abstract protected function toPublic(array $row): array;

    /** Formato do admin: o público mais id, position e active. */
    protected function toAdmin(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            ...$this->toPublic($row),
            'position' => (int) $row['position'],
            'active' => (bool) $row['active'],
        ];
    }

    /**
     * GET público: só itens ativos e publicados, na ordem publicada.
     * Com `?preview=<token>` (simulador do admin) devolve a versão em
     * rascunho; token inválido ou vencido dá 401, nunca cai na publicada.
     */
    public function listPublic(Request $request): Response
    {
        $preview = $request->query('preview');
        if ($preview !== null) {
            if ($this->previewTokens === null) {
                throw new HttpException(401, 'Pré-visualização indisponível');
            }
            $this->previewTokens->verify($preview);
            return Response::json($this->draftView());
        }

        $stmt = $this->db->prepare(
            "SELECT t.* FROM {$this->table()} t
             WHERE t.active = 1 AND NOT EXISTS (
                 SELECT 1 FROM item_drafts d
                 WHERE d.resource = ? AND d.item_id = t.id AND d.status = 'new'
             )
             ORDER BY t.position, t.id",
        );
        $stmt->execute([$this->table()]);
        return Response::json(array_map($this->toPublic(...), $stmt->fetchAll()));
    }

    /**
     * Lista do admin: cada item com os campos do rascunho no topo (o que
     * será publicado; o publicado quando não há rascunho), mais `status`,
     * `published` (null se novo) e `draft` (null se não há alteração ou se é
     * exclusão), na ordem do rascunho.
     */
    public function listAdmin(Request $request): Response
    {
        return Response::json(array_map($this->toItem(...), $this->loadAll()));
    }

    /** Cria no fim da lista, como rascunho novo (o app não vê até publicar). */
    public function create(Request $request): Response
    {
        $data = $request->json();
        $columns = $this->validate($data);
        $columns['active'] = $this->activeFlag($data, true);
        $positions = array_map(fn ($row) => (int) $row['position'], $this->loadAll());
        $columns['position'] = $positions === [] ? 0 : max($positions) + 1;

        $id = $this->transaction(function () use ($columns) {
            // A linha guarda os mesmos valores, mas fica oculta do app pelo
            // status `new` até ser publicada.
            $names = array_keys($columns);
            $this->db->prepare(sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                $this->table(),
                implode(', ', $names),
                implode(', ', array_fill(0, count($names), '?')),
            ))->execute(array_values($columns));
            $id = (int) $this->db->lastInsertId();
            $this->saveDraft($id, 'new', $columns);
            return $id;
        });

        return Response::json($this->toItem($this->findRow($id)), 201);
    }

    /**
     * Substitui os campos do rascunho do item (PUT): o corpo deve vir
     * completo. Voltar aos valores publicados descarta o rascunho.
     */
    public function update(Request $request, int $id): Response
    {
        $row = $this->findRow($id);
        if ($row['_status'] === 'deleted') {
            throw new HttpException(409, 'Item com exclusão pendente. Desfaça a exclusão antes de editar.');
        }
        $data = $request->json();
        $columns = $this->validate($data);
        $columns['active'] = $this->activeFlag($data, (bool) $row['active']);
        $columns['position'] = (int) $row['position'];

        $this->saveDraft($id, $row['_status'] === 'new' ? 'new' : 'modified', $columns);
        return Response::json($this->toItem($this->findRow($id)));
    }

    /**
     * Exclui: um item novo some de vez; um publicado fica com exclusão
     * pendente (o app continua vendo até publicar). Repetir é inofensivo.
     */
    public function delete(Request $request, int $id): Response
    {
        $row = $this->findRow($id);
        match ($row['_status']) {
            'new' => $this->hardDelete($id),
            'deleted' => null,
            default => $this->saveDraft($id, 'deleted', null),
        };
        return Response::noContent();
    }

    /**
     * Reordena o rascunho: o corpo `{"ids": [...]}` deve trazer todos os ids
     * da tabela, cada um uma vez, na nova ordem. Cada item cuja posição muda
     * ganha um rascunho com a posição nova; publicar o item aplica só a dele
     * (até todos serem publicados, posições podem empatar: o desempate é o
     * id). Itens com exclusão pendente não mudam.
     */
    public function reorder(Request $request): Response
    {
        $ids = $request->json()['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, 'is_int') !== $ids) {
            throw new HttpException(422, 'Envie "ids" como uma lista de números');
        }
        $rows = $this->loadAll();
        $current = array_map(fn ($row) => (int) $row['id'], $rows);
        $sortedIds = $ids;
        $existing = $current;
        sort($sortedIds);
        sort($existing);
        if ($sortedIds !== $existing) {
            throw new HttpException(422, 'A lista deve conter todos os itens, sem repetição');
        }

        // Mesma ordem: nada muda (evita rascunhos só por buracos nas posições).
        if ($ids !== $current) {
            $byId = array_column($rows, null, 'id');
            $this->transaction(function () use ($ids, $byId) {
                foreach ($ids as $position => $id) {
                    $row = $byId[$id];
                    if ($row['_status'] === 'deleted' || (int) $row['position'] === $position) {
                        continue;
                    }
                    $columns = $this->dataOf($row);
                    $columns['position'] = $position;
                    $this->saveDraft($id, $row['_status'] === 'new' ? 'new' : 'modified', $columns);
                }
            });
        }

        return $this->listAdmin($request);
    }

    /**
     * Publica o rascunho do item: aplica as colunas (novo/alterado) ou apaga
     * a linha (exclusão, 204). Sem rascunho dá 409.
     */
    public function publish(Request $request, int $id): Response
    {
        $row = $this->findRow($id);
        switch ($row['_status']) {
            case 'published':
                throw new HttpException(409, 'Não há alterações para publicar');
            case 'deleted':
                $this->hardDelete($id);
                return Response::noContent();
        }

        $columns = $this->dataOf($row);
        $columns['active'] = (int) $columns['active'];
        $this->transaction(function () use ($id, $columns) {
            $sets = implode(', ', array_map(fn ($name) => "$name = ?", array_keys($columns)));
            $this->db->prepare("UPDATE {$this->table()} SET $sets WHERE id = ?")
                ->execute([...array_values($columns), $id]);
            $this->deleteDraft($id);
        });
        return Response::json($this->toItem($this->findRow($id)));
    }

    /**
     * Descarta o rascunho do item: volta ao publicado (200 com o item) ou,
     * se o item é novo, apaga-o (204). Sem rascunho dá 409.
     */
    public function discard(Request $request, int $id): Response
    {
        $row = $this->findRow($id);
        switch ($row['_status']) {
            case 'published':
                throw new HttpException(409, 'Não há rascunho para descartar');
            case 'new':
                $this->hardDelete($id);
                return Response::noContent();
        }
        $this->deleteDraft($id);
        return Response::json($this->toItem($this->findRow($id)));
    }

    /**
     * Versão em rascunho do que o app veria: rascunhos aplicados, novos
     * incluídos, exclusões pendentes fora, só ativos, na ordem do rascunho.
     */
    private function draftView(): array
    {
        $rows = array_filter(
            $this->loadAll(),
            fn ($row) => $row['_status'] !== 'deleted' && (bool) $row['active'],
        );
        return array_map($this->toPublic(...), array_values($rows));
    }

    /**
     * Todas as linhas com o rascunho aplicado por cima (quando há), em
     * ordem de position (do rascunho) e id. Cada linha leva `_status` e
     * `_published` (as colunas publicadas, ou null se novo).
     *
     * @return list<array<string, mixed>>
     */
    private function loadAll(?int $id = null): array
    {
        $sql = "SELECT t.*, d.status AS _draft_status, d.data AS _draft_data
                FROM {$this->table()} t
                LEFT JOIN item_drafts d ON d.resource = ? AND d.item_id = t.id";
        $params = [$this->table()];
        if ($id !== null) {
            $sql .= ' WHERE t.id = ?';
            $params[] = $id;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $status = $row['_draft_status'] ?? 'published';
            $draft = $row['_draft_data'] !== null ? json_decode($row['_draft_data'], true) : null;
            unset($row['_draft_status'], $row['_draft_data']);
            $published = $this->dataOf($row);
            if (is_array($draft) && $status !== 'deleted') {
                $row = array_replace($row, array_intersect_key($draft, $published));
            }
            $row['_status'] = $status;
            $row['_published'] = $status === 'new' ? null : $published;
            $rows[] = $row;
        }
        usort($rows, fn ($a, $b) => [(int) $a['position'], (int) $a['id']] <=> [(int) $b['position'], (int) $b['id']]);
        return $rows;
    }

    /** @return array<string, mixed> linha com rascunho aplicado; 404 se não existir. */
    private function findRow(int $id): array
    {
        $rows = $this->loadAll($id);
        if ($rows === []) {
            throw new HttpException(404, 'Item não encontrado');
        }
        return $rows[0];
    }

    /** Formato do admin com rascunho; ver [listAdmin]. */
    private function toItem(array $row): array
    {
        $status = $row['_status'];
        $nested = function (array $columns) use ($row): array {
            $item = $this->toAdmin(['id' => $row['id']] + $columns);
            unset($item['id']);
            return $item;
        };
        $published = $row['_published'] !== null ? $nested($row['_published']) : null;
        $draft = in_array($status, ['new', 'modified'], true) ? $nested($this->dataOf($row)) : null;
        // Na exclusão pendente o topo mostra o publicado (o que será apagado).
        $top = $status === 'deleted' ? ['id' => $row['id']] + $row['_published'] : $row;
        return [
            ...$this->toAdmin($top),
            'status' => $status,
            'published' => $published,
            'draft' => $draft,
        ];
    }

    /**
     * Colunas de conteúdo + position e active de uma linha, com tipos
     * normalizados (para comparar rascunho e publicado).
     *
     * @return array<string, mixed>
     */
    private function dataOf(array $row): array
    {
        $data = [];
        foreach ($this->columns() as $column) {
            $data[$column] = isset($row[$column]) ? (string) $row[$column] : null;
        }
        $data['position'] = (int) $row['position'];
        $data['active'] = (bool) $row['active'];
        return $data;
    }

    /**
     * Grava o rascunho do item. Um `modified` igual ao publicado não é
     * alteração: o rascunho é descartado.
     */
    private function saveDraft(int $id, string $status, ?array $columns): void
    {
        assert(in_array($status, self::STATUSES, true));
        $data = null;
        if ($columns !== null) {
            $data = $this->dataOf($columns);
            if ($status === 'modified' && $data === $this->findRow($id)['_published']) {
                $this->deleteDraft($id);
                return;
            }
        }
        $this->db->prepare(
            'INSERT INTO item_drafts (resource, item_id, status, data) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), data = VALUES(data), updated_at = UTC_TIMESTAMP()',
        )->execute([
            $this->table(),
            $id,
            $status,
            $data === null ? null : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    private function deleteDraft(int $id): void
    {
        $this->db->prepare('DELETE FROM item_drafts WHERE resource = ? AND item_id = ?')
            ->execute([$this->table(), $id]);
    }

    private function hardDelete(int $id): void
    {
        $this->transaction(function () use ($id) {
            $this->db->prepare("DELETE FROM {$this->table()} WHERE id = ?")->execute([$id]);
            $this->deleteDraft($id);
        });
    }

    private function transaction(callable $work): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function activeFlag(array $data, bool $default): int
    {
        $active = $data['active'] ?? $default;
        if (!is_bool($active)) {
            throw new HttpException(422, 'Dados inválidos', ['active' => 'Deve ser true ou false']);
        }
        return (int) $active;
    }
}

/** Acumula erros de validação por campo e lança um único 422 no fim. */
final class Validator
{
    /** @var array<string, string> */
    private array $errors = [];

    public function __construct(private readonly array $data)
    {
    }

    /** Valor de uma lista fixa de opções (obrigatório). */
    public function enum(string $field, array $options): ?string
    {
        $value = $this->data[$field] ?? null;
        if (!is_string($value) || !in_array($value, $options, true)) {
            $this->errors[$field] = 'Use um destes valores: ' . implode(', ', $options);
            return null;
        }
        return $value;
    }

    /** Texto obrigatório, sem espaços nas pontas, de 1 a [max] caracteres. */
    public function text(string $field, int $max): ?string
    {
        $value = $this->data[$field] ?? null;
        $value = is_string($value) ? trim($value) : null;
        if ($value === null || $value === '' || mb_strlen($value) > $max) {
            $this->errors[$field] = "Obrigatório, até $max caracteres";
            return null;
        }
        return $value;
    }

    /** Identificador: letras minúsculas, números e `_` (ícones, rotas). */
    public function identifier(string $field, int $max): ?string
    {
        $value = $this->data[$field] ?? null;
        if (!is_string($value) || !preg_match('/^[a-z][a-z0-9_]{0,' . ($max - 1) . '}$/', $value)) {
            $this->errors[$field] = 'Use letras minúsculas, números e _ (ex.: credit_card)';
            return null;
        }
        return $value;
    }

    /**
     * Url http(s) absoluta. Aceita marcadores `{user.campo}`, que o app troca
     * pelos dados do usuário.
     */
    public function url(string $field): ?string
    {
        $value = $this->data[$field] ?? null;
        $check = is_string($value) ? preg_replace('/\{[\w.]+\}/', 'x', $value) : null;
        if (
            !is_string($value) || mb_strlen($value) > 500 ||
            filter_var($check, FILTER_VALIDATE_URL) === false ||
            !preg_match('#^https?://#i', $value)
        ) {
            $this->errors[$field] = 'Informe uma url http(s) válida, até 500 caracteres';
            return null;
        }
        return $value;
    }

    /**
     * Url aberta na webview do app: como [url], mas só https e só de um host
     * de [WebViewHosts::ALLOWED]. Sem isso o item seria salvo e o app se
     * recusaria a abrir a página.
     */
    public function webviewUrl(string $field): ?string
    {
        $value = $this->url($field);
        if ($value === null) {
            return null;
        }
        $check = (string) preg_replace('/\{[\w.]+\}/', 'x', $value);
        $scheme = strtolower((string) parse_url($check, PHP_URL_SCHEME));
        $host = (string) parse_url($value, PHP_URL_HOST);
        if ($scheme !== 'https' || str_contains($host, '{') || !WebViewHosts::allows($host)) {
            $this->errors[$field] = 'A webview do app só abre urls https destes domínios: '
                . implode(', ', WebViewHosts::ALLOWED);
            return null;
        }
        return $value;
    }

    /** Cor opcional em #RRGGBB, devolvida em maiúsculas. */
    public function color(string $field): ?string
    {
        $value = $this->data[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !preg_match('/^#[0-9a-fA-F]{6}$/', $value)) {
            $this->errors[$field] = 'Use o formato #RRGGBB';
            return null;
        }
        return strtoupper($value);
    }

    public function check(): void
    {
        if ($this->errors !== []) {
            throw new HttpException(422, 'Dados inválidos', $this->errors);
        }
    }
}

/** Hosts que a webview do app abre. */
final class WebViewHosts
{
    /**
     * Manter igual a `WebViewConstants.allowedHosts` do app
     * (rppay: lib/core/constants/web_view_constants.dart), com a mesma regra:
     * host exato, ou `*.` para qualquer subdomínio (sem o domínio puro).
     */
    public const ALLOWED = ['webview.ronipaschoal.com.br'];

    public static function allows(string $host): bool
    {
        $host = strtolower($host);
        foreach (self::ALLOWED as $pattern) {
            $pattern = strtolower($pattern);
            $ok = str_starts_with($pattern, '*.')
                ? str_ends_with($host, substr($pattern, 1))
                : $host === $pattern;
            if ($ok) {
                return true;
            }
        }
        return false;
    }
}

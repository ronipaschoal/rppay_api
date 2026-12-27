<?php

// Copie para config.php e preencha. Em produção, o config.php é gerado pelo
// workflow de deploy a partir dos secrets do GitHub: nunca o versione.
return [
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'rppay',
        'user' => 'rppay',
        'password' => '',
    ],
    // Origens que podem chamar as rotas /admin (o app admin).
    'allowed_origins' => [
        'https://admin.rppay.ronipaschoal.com.br',
    ],
    // Origens que podem chamar as rotas /auth, /account e /pix (o app RP Pay na web). O app no
    // celular não manda Origin. Em desenvolvimento, inclua a origem local do
    // flutter run (ex.: http://localhost:8080). Sem a chave, vale só a de produção.
    'app_origins' => [
        'https://rppay.ronipaschoal.com.br',
    ],
    // Necessário só para criar o primeiro admin (POST /admin/setup). Depois
    // disso, pode ficar vazio.
    'setup_token' => '',
    // Token da rota POST /admin/migrate, que o deploy chama para aplicar as
    // migrações de migrations/. Vazio: a rota responde 404.
    'migration_token' => '',
    // production ou development; fora de production a API manda
    // X-Robots-Tag: noindex.
    'environment' => 'production',
];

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

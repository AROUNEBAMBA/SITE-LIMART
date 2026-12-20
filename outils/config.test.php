<?php
// Réglages utilisés UNIQUEMENT par les tests automatiques (npm test).
return [
    'destinataire' => 'contactlimart@gmail.com',
    'db' => [
        'hote'         => '127.0.0.1',
        'port'         => 3307,
        'nom'          => 'limart_test', // base séparée : les tests n'effacent jamais vos données locales
        'utilisateur'  => 'limart',
        'mot_de_passe' => 'limart-local',
    ],
    // Faux serveur d'e-mails local : rien ne part vers Gmail.
    'smtp' => [
        'hote'         => '127.0.0.1',
        'port'         => 2526,
        'securite'     => 'aucune',
        'utilisateur'  => 'contact@limart.test',
        'mot_de_passe' => 'test',
    ],
    'admin_email' => 'contactlimart@gmail.com',
    'admin_mot_de_passe' => 'admin-local-2026',
    'admin_totp_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', // clé fixe des tests
    'admin_codes_secours' => ['22f327bdc82bb6b31db785b8a208d67e6e477cd3116720258e16e6cffc7737d3'], // TEST-ABCD-EFGH
    'limite_10_min' => 5,
];

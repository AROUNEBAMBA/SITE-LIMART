<?php
/*
 * LIMART : MODÈLE de réglages. Copiez ce fichier en config.php et remplissez-le (voir README.md).
 * config.php n'est jamais enregistré sur GitHub (mots de passe et clé de double authentification).
 * Ce fichier est protégé : il ne peut pas être ouvert depuis le navigateur.
 */
return [

    // Adresse qui reçoit les demandes du site.
    'destinataire' => 'contactlimart@gmail.com',

    // Base de données MySQL (hPanel > Bases de données > Gestion).
    'db' => [
        'hote'         => 'localhost',
        'port'         => 3306,
        'nom'          => 'A_REMPLIR',   // ex. u123456789_limart
        'utilisateur'  => 'A_REMPLIR',   // ex. u123456789_limart
        'mot_de_passe' => 'A_REMPLIR',
    ],

    // Envoi des e-mails par une boîte mail Hostinger (recommandé : meilleure arrivée dans Gmail).
    // Laisser 'hote' vide pour utiliser l'envoi PHP simple de Hostinger.
    'smtp' => [
        'hote'         => 'smtp.hostinger.com',
        'port'         => 465,
        'securite'     => 'ssl',         // ssl (port 465), tls (port 587) ou aucune
        'utilisateur'  => 'A_REMPLIR',   // ex. contact@votre-domaine.com
        'mot_de_passe' => 'A_REMPLIR',
    ],

    // Adresse e-mail autorisée à se connecter à l'espace administrateur (double authentification).
    // Seule cette adresse reçoit le code unique et le lien de connexion.
    'admin_email' => 'contactlimart@gmail.com',

    // Adresse publique du site (facultatif, ex. 'https://limart.fr' ; sinon détectée automatiquement).
    'url_site' => '',

    // Mot de passe de l'espace de gestion des œuvres (votre-site/admin/).
    // Au moins 10 caractères (ou hash généré par password_hash()).
    // Tant qu'il vaut A_REMPLIR, l'espace de gestion reste fermé.
    'admin_mot_de_passe' => 'A_REMPLIR',

    // Nombre maximum de demandes par visiteur sur 10 minutes (protection anti-spam).
    'limite_10_min' => 5,
];

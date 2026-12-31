<?php
/*
 * LIMART : fonctions communes (base de données, œuvres, photos).
 * Ce dossier est protégé : il ne peut pas être ouvert depuis le navigateur.
 */
declare(strict_types=1);

date_default_timezone_set('Europe/Paris');

const RACINE = __DIR__ . '/..';
const DOSSIER_PHOTOS = 'img/oeuvres';          // photos ajoutées depuis l'espace de gestion
const PHOTO_COTE_MAX = 2400;                   // pixels (côté le plus long)
const PHOTO_POIDS_MAX = 20 * 1024 * 1024;      // 20 Mo
const DOSSIER_PUB = 'img/pub';                 // photo ou vidéo de la publicité (espace artiste)
const VIDEO_POIDS_MAX = 100 * 1024 * 1024;     // 100 Mo
const VIDEO_TYPES = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'];
const DOSSIER_UNIVERS = 'img/univers';         // photos et vidéos « L'univers de l'artiste » (espace artiste)
const UNIVERS_MAX = 24;                        // nombre de photos et vidéos au maximum
const AFFICHE_MAX = 20;                        // photos de l'affiche (publicité) au maximum

require_once __DIR__ . '/registre.php';

function config(): array
{
    static $c = null;
    return $c ??= require (getenv('LIMART_CONFIG') ?: RACINE . '/config.php');
}

function db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $c = config()['db'];
    $db = new PDO(
        "mysql:host={$c['hote']};port={$c['port']};dbname={$c['nom']};charset=utf8mb4",
        $c['utilisateur'],
        $c['mot_de_passe'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5]
    );
    preparer_tables($db);
    return $db;
}

function preparer_tables(PDO $db): void
{
    $existait = (bool)$db->query("SHOW TABLES LIKE 'oeuvres'")->fetchColumn();
    $db->exec("CREATE TABLE IF NOT EXISTS oeuvres (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        slug VARCHAR(90) NOT NULL UNIQUE,
        titre VARCHAR(120) NOT NULL,
        dimensions VARCHAR(60) NOT NULL DEFAULT '',
        creation VARCHAR(80) NOT NULL DEFAULT '',
        technique VARCHAR(80) NOT NULL DEFAULT 'Peinture sur toile',
        prix VARCHAR(40) NOT NULL DEFAULT '',
        texte TEXT NOT NULL,
        description_image VARCHAR(255) NOT NULL DEFAULT '',
        image VARCHAR(255) NOT NULL,
        largeur INT UNSIGNED NOT NULL DEFAULT 1050,
        hauteur INT UNSIGNED NOT NULL DEFAULT 1400,
        ordre INT NOT NULL DEFAULT 0,
        visible TINYINT(1) NOT NULL DEFAULT 1,
        vente VARCHAR(10) NOT NULL DEFAULT 'en_vente',
        cree_le DATETIME NOT NULL,
        modifie_le DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Statut commercial de chaque œuvre : « en_vente » ou « vendu » (ajouté aux bases déjà installées).
    if (!$db->query("SHOW COLUMNS FROM oeuvres LIKE 'vente'")->fetchColumn()) {
        $db->exec("ALTER TABLE oeuvres ADD COLUMN vente VARCHAR(10) NOT NULL DEFAULT 'en_vente' AFTER visible");
    }
    $db->exec("CREATE TABLE IF NOT EXISTS connexions_admin (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ip_hash CHAR(64) NOT NULL,
        quand DATETIME NOT NULL,
        INDEX idx_ip (ip_hash, quand)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Messages envoyés par le formulaire de contact (même table que contact.php), affichés dans l'espace artiste.
    $db->exec("CREATE TABLE IF NOT EXISTS demandes (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        recue_le DATETIME NOT NULL,
        nom VARCHAR(120) NOT NULL,
        email VARCHAR(160) NOT NULL,
        telephone VARCHAR(40) NOT NULL DEFAULT '',
        oeuvre VARCHAR(120) NOT NULL,
        message TEXT NOT NULL,
        statut VARCHAR(20) NOT NULL DEFAULT 'recue',
        erreur VARCHAR(500) NULL,
        ip_hash CHAR(64) NOT NULL,
        INDEX idx_ip (ip_hash, recue_le)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$db->query("SHOW COLUMNS FROM demandes LIKE 'traitee'")->fetchColumn()) {
        $db->exec("ALTER TABLE demandes ADD COLUMN traitee TINYINT(1) NOT NULL DEFAULT 0");
    }
    // Publicité affichée sous le titre du site (une seule, gérée dans l'espace artiste).
    $db->exec("CREATE TABLE IF NOT EXISTS publicite (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        type VARCHAR(10) NOT NULL DEFAULT 'texte',
        titre VARCHAR(120) NOT NULL DEFAULT '',
        texte TEXT NOT NULL,
        fichier VARCHAR(255) NOT NULL DEFAULT '',
        largeur INT UNSIGNED NOT NULL DEFAULT 0,
        hauteur INT UNSIGNED NOT NULL DEFAULT 0,
        actif TINYINT(1) NOT NULL DEFAULT 0,
        modifie_le DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // L'univers de l'artiste : photos et vidéos en miniature sur l'accueil (ajoutées dans l'espace artiste).
    $db->exec("CREATE TABLE IF NOT EXISTS univers (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        type VARCHAR(10) NOT NULL DEFAULT 'photo',
        fichier VARCHAR(255) NOT NULL,
        titre VARCHAR(120) NOT NULL DEFAULT '',
        largeur INT UNSIGNED NOT NULL DEFAULT 0,
        hauteur INT UNSIGNED NOT NULL DEFAULT 0,
        ordre INT NOT NULL DEFAULT 0,
        cree_le DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Photos de l'affiche (publicité) : petites sur le site, elles s'agrandissent au clic avec leur description.
    $db->exec("CREATE TABLE IF NOT EXISTS publicite_photos (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        type VARCHAR(10) NOT NULL DEFAULT 'photo',
        fichier VARCHAR(255) NOT NULL,
        titre VARCHAR(120) NOT NULL DEFAULT '',
        description TEXT NOT NULL,
        largeur INT UNSIGNED NOT NULL DEFAULT 0,
        hauteur INT UNSIGNED NOT NULL DEFAULT 0,
        ordre INT NOT NULL DEFAULT 0,
        cree_le DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Chaque élément de l'affiche est une photo, une vidéo ou un simple texte (ajouté aux bases déjà installées).
    if (!$db->query("SHOW COLUMNS FROM publicite_photos LIKE 'type'")->fetchColumn()) {
        $db->exec("ALTER TABLE publicite_photos ADD COLUMN type VARCHAR(10) NOT NULL DEFAULT 'photo' AFTER id");
    }
    // Photo, vidéo, texte et lien peuvent aller ensemble : « fichier » garde la photo, « video » la vidéo.
    foreach (['publicite', 'publicite_photos'] as $t) {
        if (!$db->query("SHOW COLUMNS FROM $t LIKE 'video'")->fetchColumn()) {
            $db->exec("ALTER TABLE $t ADD COLUMN video VARCHAR(255) NOT NULL DEFAULT '' AFTER fichier");
            $db->exec("UPDATE $t SET video = fichier, fichier = '', largeur = 0, hauteur = 0 WHERE type = 'video'");
        }
        if (!$db->query("SHOW COLUMNS FROM $t LIKE 'lien'")->fetchColumn()) {
            $db->exec("ALTER TABLE $t ADD COLUMN lien VARCHAR(500) NOT NULL DEFAULT '' AFTER video");
        }
    }
    preparer_registre($db);
    // Double authentification : dernier code de l'application accepté (anti-rejeu) et codes de secours déjà utilisés.
    $db->exec("CREATE TABLE IF NOT EXISTS securite_admin (
        cle VARCHAR(80) NOT NULL PRIMARY KEY,
        valeur VARCHAR(64) NOT NULL DEFAULT '',
        quand DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS journal_admin (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        quand DATETIME NOT NULL,
        evenement VARCHAR(60) NOT NULL,
        detail VARCHAR(180) NOT NULL DEFAULT '',
        ip_hash CHAR(64) NOT NULL,
        INDEX idx_quand (quand)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Première installation : on reprend les sept œuvres de départ présentes sur le site.
    if (!$existait) {
        $q = $db->prepare('INSERT INTO oeuvres (slug, titre, dimensions, creation, prix, texte, description_image, image, largeur, hauteur, ordre, vente, cree_le, modifie_le)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())');
        foreach (oeuvres_de_depart() as $i => $o) {
            $img = 'img/' . $o[0] . '.jpg';
            $taille = @getimagesize(RACINE . '/' . $img) ?: [1050, 1400];
            $q->execute([$o[0], $o[1], $o[2], $o[3], $o[4], $o[5], $o[6], $img, $taille[0], $taille[1], ($i + 1) * 10, $o[7] ?? 'en_vente']);
        }
    }
}

function oeuvres_de_depart(): array
{
    // Ordre du site ; 8e valeur facultative : statut de vente (« en_vente » par défaut, ou « vendu »).
    return [
        ['souverain', 'Souverain', '', '', '56 000 €', "Une figure frontale réduite à sa masse essentielle : un buste vert profond, un ovale rouge vif à la place du visage et une auréole d'or épaisse qui tranche net entre le rouge incandescent et le bleu nuit. L'épaule blanche vient casser la symétrie, comme un rappel brut de matière, tandis que la touche noire qui contourne le buste ancre l'ensemble. Pas de détail superflu, juste la tension des aplats, la densité de la pâte et une présence silencieuse qui tient la pièce sans demander la permission.", "buste vert au visage ovale rouge sous une auréole d'or, fond rouge à gauche et bleu nuit à droite", 'vendu'],
        ['dame-soul', 'Dame Soul', '50 × 60 cm', '7 mois de peinture', '190 000 €', "Elle n'a pas de visage, parce qu'elle n'en a plus besoin. Elle est âme avant d'être personne. Tout ce qui l'entoure a brûlé, tourbillonné, traversé, et elle est restée debout. Dame Soul ne cherche plus à ressembler : elle est ce qui demeure quand le monde cesse de te définir.", 'silhouette verte à tête grise sur fond de tourbillons rouges, orange et bleus'],
        ['ejecteur', 'Éjecteur de conscience', '40 × 50 cm', '4 mois de peinture', '166 000 €', "La conscience quitte ses anciens murs. Elle est arrachée, projetée, tenue un instant en équilibre sur un fil avant de basculer vers un ailleurs qui n'a pas encore de nom. Il y a ce qui contient, ce qui libère, et ce qui monte lentement du fond. Ici, on n'habite plus sa conscience : on la regarde partir.", 'cercle rouge sur fond jaune, arches noires, blanc et turquoise'],
        ['libertas', 'Libertas', '40 × 50 cm', '2 ans de peinture', '190 000 €', "Un corps lutte, les bras tendus vers le haut, sans rien pour s'appuyer. La matière est fébrile, striée, comme une armure qui se fissure. Une seule jambe touche le sol : c'est assez pour tenir. Libertas n'est pas une liberté tranquille. C'est celle qu'on arrache, geste après geste, jusqu'à pouvoir s'élever.", 'figure blanche et argentée aux bras levés sur fond vert sombre'],
        ['trone-kemro', 'Trône Kemro', '40 × 50 cm', '1 an et 6 mois de travail', '137 000 €', "Un gouffre ouvert, un œil qui ne cligne pas, un siège sans roi. Autour, des boucles gravées comme des prières, des écritures anciennes, des cercles qui protègent et qui veillent. Le Trône Kemro est le siège du silence, le vide devenu sacré. On y est regardé autant qu'on regarde.", 'gouffre noir cerclé de rose, boucles gravées sur fond bleu'],
        ['ainsi-avant', "L'Ainsi et l'avant", '40 × 50 cm', '9 mois de peinture', '86 550 €', "Deux rives. D'un côté, ce qui a été : rugueux, stratifié, plein de mémoire. De l'autre, ce qui est, tel quel, un œil ouvert sur ce qui vient. Les traits qui montent en bas sont des cicatrices devenues lumière. Le tableau tient les deux ensemble, sans justification, sans excuse : l'ainsi, et l'avant.", 'grande forme rouge avec un œil vert, traits blancs, paysage bleu à gauche'],
        ['totalites', 'Les totalités', '40 × 50 cm', '6 mois de peinture', '145 999 €', "Une figure entière avance. Sa pensée déborde de son corps, trop vaste pour être contenue. Autour d'elle, les ombres et les profondeurs sont assumées, rien n'est écarté. La lumière, la nuit, le fragment et l'entier : tout est gardé. C'est le tableau de la réconciliation, devenir tout ce qu'on est, d'un seul tenant.", 'figure qui marche, grande tête bleue, fond jaune, formes violettes'],
        ['solide-gloire', 'Solide gloire', '60 × 60 cm', '8 mois de peinture', '201 000 €', "Une gloire qui ne demande plus d'être applaudie. Elle s'est faite or, matière dense, enroulée sur elle-même comme une couronne qui aurait appris à tenir sans tête. Au centre, une présence se dresse : une flamme, une tige, une fleur, un souffle vertical qui monte sans trembler. Des mains la soutiennent des deux côtés. Elles ne la retiennent pas, elles l'accompagnent.\n\nSolide gloire est la fin d'un cycle. Après le désert, après le passage, après les seuils, vient ce qui reste : une grandeur sans bruit, sans spectacle, bâtie dans le temps. Une gloire qui ne vient pas du regard des autres, mais de ce qui a tenu debout.", "forme jaune surgissant entre deux mains dorées, sous une arche d'or sur fond vert émeraude"],
    ];
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ip_hash(): string
{
    return hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|limart');
}

function admin_email(): string
{
    $c = config();
    return mb_strtolower(trim((string)($c['admin_email'] ?? $c['destinataire'] ?? '')), 'UTF-8');
}

/** Vérifie le mot de passe admin (accepte un hash password_hash() ou un texte clair). */
function verifier_mot_de_passe_admin(string $saisi, string $configure): bool
{
    if ($configure === '' || $configure === 'A_REMPLIR') return false;
    if (str_starts_with($configure, '$2y$') || str_starts_with($configure, '$2a$') || str_starts_with($configure, '$argon2')) {
        return password_verify($saisi, $configure);
    }
    return mb_strlen($configure) >= 10 && hash_equals($configure, $saisi);
}

/** URL publique de l'espace de gestion (protégée contre l'injection d'en-tête Host). */
/* ---------- Double authentification par application (Google Authenticator, Microsoft Authenticator…) ---------- */

const TOTP_PERIODE = 30;   // un nouveau code toutes les 30 secondes
const TOTP_TOLERANCE = 1;  // accepte le code précédent/suivant (décalage d'horloge du téléphone)

function base32_decoder(string $s): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s = strtoupper((string)preg_replace('/[^A-Za-z2-7]/', '', $s));
    $bits = '';
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        $bits .= str_pad(decbin((int)strpos($alphabet, $s[$i])), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    for ($i = 0; $i + 8 <= strlen($bits); $i += 8) $out .= chr((int)bindec(substr($bits, $i, 8)));
    return $out;
}

/** Code à 6 chiffres (RFC 6238) pour un pas de temps donné. */
function totp_code(string $cle, int $pas): string
{
    $h = hash_hmac('sha1', pack('J', $pas), $cle, true);
    $o = ord($h[19]) & 0x0f;
    $n = (unpack('N', substr($h, $o, 4))[1] & 0x7fffffff) % 1000000;
    return sprintf('%06d', $n);
}

/** Clé secrète de l'application, ou null si elle n'est pas (correctement) configurée. */
function totp_secret(): ?string
{
    $s = strtoupper(trim((string)(config()['admin_totp_secret'] ?? '')));
    return preg_match('/^[A-Z2-7]{16,}$/', $s) ? $s : null;
}

/** Renvoie le pas de temps du code s'il est valide, sinon null. */
function totp_verifier(string $code, ?int $maintenant = null): ?int
{
    $secret = totp_secret();
    if ($secret === null || !preg_match('/^\d{6}$/', $code)) return null;
    $cle = base32_decoder($secret);
    $pas = intdiv($maintenant ?? time(), TOTP_PERIODE);
    $trouve = null;
    for ($d = -TOTP_TOLERANCE; $d <= TOTP_TOLERANCE; $d++) {
        if (hash_equals(totp_code($cle, $pas + $d), $code)) $trouve = $pas + $d; // pas de sortie anticipée
    }
    return $trouve;
}

/** Code de secours : 12 caractères (ex. ABCD-EFGH-JKLM), majuscules, sans tirets ni espaces. */
function normaliser_code_secours(string $s): string
{
    return strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $s));
}

/** Empreinte (sha256) du code de secours s'il figure dans config.php, sinon null. */
function code_secours_valide(string $code): ?string
{
    $code = normaliser_code_secours($code);
    if (!preg_match('/^[A-Z2-7]{12}$/', $code)) return null;
    $empreinte = hash('sha256', $code);
    $trouve = null;
    foreach ((array)(config()['admin_codes_secours'] ?? []) as $attendu) {
        if (is_string($attendu) && hash_equals(strtolower($attendu), $empreinte)) $trouve = $empreinte;
    }
    return $trouve;
}

function url_admin(): string
{
    $fixe = trim((string)(config()['url_site'] ?? ''));
    if ($fixe !== '') return rtrim($fixe, '/') . '/admin/';
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $hoteBrut = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $hote = preg_replace('/[^a-zA-Z0-9.:\-]/', '', $hoteBrut) ?: 'localhost';
    $dossier = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php')), '/');
    return ($https ? 'https' : 'http') . '://' . $hote . ($dossier ?: '/admin') . '/';
}

function journal_admin(string $evenement, string $detail = ''): void
{
    try {
        db()->prepare('INSERT INTO journal_admin (quand, evenement, detail, ip_hash) VALUES (?, ?, ?, ?)')
            ->execute([date('Y-m-d H:i:s'), mb_substr($evenement, 0, 60), mb_substr($detail, 0, 180), ip_hash()]);
    } catch (Throwable $e) {
        error_log('[LIMART] journal_admin : ' . $e->getMessage());
    }
}

function entete_mime(string $s): string
{
    return '=?UTF-8?B?' . base64_encode($s) . '?=';
}

/** Envoi SMTP minimal (SSL, STARTTLS ou sans chiffrement), avec authentification. */
function envoyer_smtp(array $s, string $de, string $a, string $donnees): void
{
    $securite = $s['securite'] ?? 'ssl';
    $prefixe = $securite === 'ssl' ? 'ssl://' : 'tcp://';
    $f = @stream_socket_client($prefixe . $s['hote'] . ':' . (int)$s['port'], $errno, $errstr, 15);
    if (!$f) throw new RuntimeException("Connexion SMTP impossible : $errstr");
    stream_set_timeout($f, 15);

    $lire = function (array $attendus) use ($f): string {
        $rep = '';
        while (($l = fgets($f, 1024)) !== false) {
            $rep .= $l;
            if (strlen($l) < 4 || $l[3] !== '-') break;
        }
        if (!in_array((int)substr($rep, 0, 3), $attendus, true)) {
            throw new RuntimeException('SMTP : ' . trim($rep ?: 'pas de réponse'));
        }
        return $rep;
    };
    $cmd = function (string $c, array $attendus) use ($f, $lire): string {
        fwrite($f, $c . "\r\n");
        return $lire($attendus);
    };

    $lire([220]);
    $nomHote = gethostname() ?: 'localhost';
    $cmd("EHLO $nomHote", [250]);
    if ($securite === 'tls') {
        $cmd('STARTTLS', [220]);
        if (!stream_socket_enable_crypto($f, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('STARTTLS impossible');
        $cmd("EHLO $nomHote", [250]);
    }
    if (!empty($s['utilisateur'])) {
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode($s['utilisateur']), [334]);
        $cmd(base64_encode($s['mot_de_passe']), [235]);
    }
    $cmd("MAIL FROM:<$de>", [250]);
    $cmd("RCPT TO:<$a>", [250, 251]);
    $cmd('DATA', [354]);
    $donnees = preg_replace('/^\./m', '..', $donnees);
    $cmd($donnees . "\r\n.", [250]);
    $cmd('QUIT', [221]);
    fclose($f);
}

/** Envoie un e-mail multipart (texte + HTML) via SMTP Hostinger ou mail() en secours. */
function envoyer_email(string $destinataire, string $sujet, string $texte, string $html, ?string $replyToNom = null, ?string $replyToEmail = null): void
{
    $cfg = config();
    $smtp = $cfg['smtp'] ?? [];
    $utiliseSmtp = !empty($smtp['hote']) && ($smtp['utilisateur'] ?? '') !== 'A_REMPLIR';
    $domaine = preg_replace(['/:\d+$/', '/^www\./i', '/[^a-zA-Z0-9.\-]/'], '', $_SERVER['HTTP_HOST'] ?? 'localhost') ?: 'localhost';
    $expediteur = $utiliseSmtp && !empty($smtp['utilisateur']) && str_contains($smtp['utilisateur'], '@')
        ? $smtp['utilisateur']
        : 'no-reply@' . $domaine;

    $frontiere = 'limart-' . bin2hex(random_bytes(8));
    $entetes = [
        'Date: ' . date('r'),
        'From: ' . entete_mime('LIMART') . " <$expediteur>",
        "To: <$destinataire>",
    ];
    if ($replyToEmail) {
        $entetes[] = 'Reply-To: ' . entete_mime($replyToNom ?: $replyToEmail) . " <$replyToEmail>";
    }
    array_push(
        $entetes,
        'Subject: ' . entete_mime($sujet),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domaine . '>',
        'MIME-Version: 1.0',
        "Content-Type: multipart/alternative; boundary=\"$frontiere\""
    );
    $corps = "--$frontiere\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($texte))
        . "--$frontiere\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html))
        . "--$frontiere--\r\n";

    if ($utiliseSmtp) {
        envoyer_smtp($smtp, $expediteur, $destinataire, implode("\r\n", $entetes) . "\r\n\r\n" . $corps);
        return;
    }
    $autres = array_filter($entetes, fn($l) => !preg_match('/^(To|Subject):/', $l));
    if (!mail($destinataire, entete_mime($sujet), $corps, implode("\r\n", $autres), '-f' . $expediteur)) {
        throw new RuntimeException('La fonction mail() a échoué');
    }
}

/** Identifiant lisible et unique pour l'adresse de l'œuvre (ex. « dame-soul »). */
function creer_slug(string $titre, ?int $saufId = null): string
{
    // Accents retirés de la même façon sur tous les serveurs.
    $s = strtr(mb_strtolower($titre, 'UTF-8'), [
        'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ì' => 'i',
        'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ø' => 'o', 'œ' => 'oe',
        'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u', 'ÿ' => 'y', 'ý' => 'y', 'ñ' => 'n', 'ß' => 'ss',
    ]);
    $s = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($s)) ?? '', '-');
    $s = substr($s, 0, 80) ?: 'oeuvre';
    $base = $s;
    $q = db()->prepare('SELECT COUNT(*) FROM oeuvres WHERE slug = ? AND id <> ?');
    for ($n = 2; ; $n++) {
        $q->execute([$s, $saufId ?? 0]);
        if (!(int)$q->fetchColumn()) return $s;
        $s = $base . '-' . $n;
    }
}

/**
 * Vérifie et prépare une photo envoyée : uniquement JPEG, PNG ou WebP,
 * redressée (photos de téléphone), réduite à 2400 px, enregistrée en JPEG.
 * Retourne [chemin relatif, largeur, hauteur].
 */
/** Langue du visiteur des pages publiques : ?lang=… (retenu par un cookie), sinon le cookie du site, sinon l'anglais. */
function langue_visiteur(): string
{
    $l = (string)($_GET['lang'] ?? '');
    if (in_array($l, ['en', 'fr', 'es'], true)) {
        if (!headers_sent()) setcookie('limart_langue', $l, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax']);
        return $l;
    }
    $c = (string)($_COOKIE['limart_langue'] ?? '');
    return in_array($c, ['en', 'fr', 'es'], true) ? $c : 'en';
}

function enregistrer_photo(array $f, string $slug, string $dossierRel = DOSSIER_PHOTOS): array
{
    $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('La photo est trop lourde (20 Mo au maximum).');
    if ($err !== UPLOAD_ERR_OK) throw new RuntimeException('La photo n\'a pas pu être reçue. Merci de réessayer.');
    if (!is_uploaded_file($f['tmp_name'])) throw new RuntimeException('Fichier invalide.');
    if ($f['size'] > PHOTO_POIDS_MAX) throw new RuntimeException('La photo est trop lourde (20 Mo au maximum).');

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($types[$mime])) throw new RuntimeException('Format non accepté : envoyez une photo JPEG, PNG ou WebP.');
    $info = @getimagesize($f['tmp_name']);
    if (!$info || $info[0] < 300 || $info[1] < 300) throw new RuntimeException('Image illisible ou trop petite (300 × 300 pixels au minimum).');

    $dossier = RACINE . '/' . $dossierRel;
    if (!is_dir($dossier) && !mkdir($dossier, 0755, true)) throw new RuntimeException('Impossible de créer le dossier des photos.');
    $nom = $slug . '-' . bin2hex(random_bytes(4)) . '.jpg';
    $cible = $dossier . '/' . $nom;

    if (function_exists('imagecreatefromstring')) {
        @ini_set('memory_limit', '768M');
        $img = @imagecreatefromstring((string)file_get_contents($f['tmp_name']));
        if (!$img) throw new RuntimeException('Image illisible.');

        // Redresse les photos prises au téléphone.
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $o = (int)(@exif_read_data($f['tmp_name'])['Orientation'] ?? 1);
            $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
            if ($angle) { $r = imagerotate($img, $angle, 0); if ($r) { imagedestroy($img); $img = $r; } }
        }

        $l = imagesx($img); $ht = imagesy($img);
        $ratio = min(1, PHOTO_COTE_MAX / max($l, $ht));
        $nl = (int)round($l * $ratio); $nh = (int)round($ht * $ratio);
        $sortie = imagecreatetruecolor($nl, $nh);
        imagefill($sortie, 0, 0, imagecolorallocate($sortie, 255, 255, 255)); // fond blanc pour les PNG transparents
        imagecopyresampled($sortie, $img, 0, 0, 0, 0, $nl, $nh, $l, $ht);
        imageinterlace($sortie, true);
        if (!imagejpeg($sortie, $cible, 88)) throw new RuntimeException('Impossible d\'enregistrer la photo.');
        imagedestroy($img); imagedestroy($sortie);
        return [$dossierRel . '/' . $nom, $nl, $nh];
    }

    // Sans la bibliothèque d'images : on garde le fichier tel quel.
    $nom = preg_replace('/\.jpg$/', '.' . $types[$mime], $nom);
    if (!move_uploaded_file($f['tmp_name'], $dossier . '/' . $nom)) throw new RuntimeException('Impossible d\'enregistrer la photo.');
    return [$dossierRel . '/' . $nom, $info[0], $info[1]];
}

/** Supprime une photo, seulement si elle a été ajoutée depuis l'espace de gestion. */
function supprimer_photo(string $chemin): void
{
    if (preg_match('#^(' . preg_quote(DOSSIER_PHOTOS, '#') . '|' . preg_quote(DOSSIER_PUB, '#') . '|' . preg_quote(DOSSIER_REGISTRE, '#') . '|' . preg_quote(DOSSIER_UNIVERS, '#') . ')/[a-z0-9-]+\.(jpg|png|webp|mp4|webm|mov)$#', $chemin)) {
        @unlink(RACINE . '/' . $chemin);
    }
}

/** Enregistre la vidéo de la publicité (MP4, WebM ou MOV, 100 Mo au maximum) ; renvoie son chemin. */
function enregistrer_video(array $f, string $dossierRel = DOSSIER_PUB, string $prefixe = 'pub'): string
{
    $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('La vidéo est trop lourde pour le serveur (100 Mo au maximum ; voir README pour augmenter la limite).');
    if ($err !== UPLOAD_ERR_OK) throw new RuntimeException('La vidéo n\'a pas pu être reçue. Merci de réessayer.');
    if (!is_uploaded_file($f['tmp_name'])) throw new RuntimeException('Fichier invalide.');
    if ($f['size'] > VIDEO_POIDS_MAX) throw new RuntimeException('La vidéo est trop lourde (100 Mo au maximum).');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!isset(VIDEO_TYPES[$mime])) throw new RuntimeException('Format non accepté : envoyez une vidéo MP4, WebM ou MOV.');
    $dossier = RACINE . '/' . $dossierRel;
    if (!is_dir($dossier) && !mkdir($dossier, 0755, true)) throw new RuntimeException('Impossible de créer le dossier des vidéos.');
    $nom = $prefixe . '-' . bin2hex(random_bytes(6)) . '.' . VIDEO_TYPES[$mime];
    if (!move_uploaded_file($f['tmp_name'], $dossier . '/' . $nom)) throw new RuntimeException('Impossible d\'enregistrer la vidéo.');
    return $dossierRel . '/' . $nom;
}


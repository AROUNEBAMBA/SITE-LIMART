<?php
/*
 * LIMART : réception du formulaire de contact.
 *  1. vérifie la demande,
 *  2. l'enregistre dans la base MySQL (table "demandes", créée automatiquement),
 *  3. l'envoie par e-mail à l'adresse de la galerie,
 *  4. note le résultat (statut "envoyee" ou "erreur") dans la base.
 * Les réglages sont dans config.php.
 */
declare(strict_types=1);

date_default_timezone_set('Europe/Paris');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$CFG = require (getenv('LIMART_CONFIG') ?: __DIR__ . '/config.php');

// Langue du visiteur (anglais, français ou espagnol) : les réponses du formulaire sont écrites dans sa langue.
$LANGUE = in_array($_POST['langue'] ?? '', ['en', 'fr', 'es'], true) ? $_POST['langue'] : 'fr';

function traduire(string $m): string
{
    global $LANGUE;
    if ($LANGUE === 'fr') return $m;
    $t = [
        'Méthode non autorisée.' => ['Method not allowed.', 'Método no permitido.'],
        'Envoi refusé.' => ['Sending refused.', 'Envío rechazado.'],
        'Merci, votre demande a bien été envoyée. Nous revenons vers vous personnellement.' => ['Thank you, your enquiry has been sent. We will get back to you personally.', 'Gracias, su solicitud ha sido enviada. Le responderemos personalmente.'],
        'Merci d\'indiquer votre nom et votre adresse e-mail.' => ['Please enter your name and email address.', 'Indique su nombre y su dirección de correo electrónico.'],
        'Un des champs est trop long.' => ['One of the fields is too long.', 'Uno de los campos es demasiado largo.'],
        'Le message est trop long (5 000 caractères au maximum).' => ['The message is too long (5,000 characters maximum).', 'El mensaje es demasiado largo (5000 caracteres como máximo).'],
        'L\'adresse e-mail ne semble pas valide.' => ['The email address does not seem valid.', 'La dirección de correo electrónico no parece válida.'],
        'Le numéro de téléphone ne semble pas valide.' => ['The phone number does not seem valid.', 'El número de teléfono no parece válido.'],
    ];
    $k = $LANGUE === 'en' ? 0 : 1;
    if (isset($t[$m])) return $t[$m][$k];
    if (preg_match('/^Plusieurs demandes viennent déjà d\'être envoyées\. Merci de patienter quelques minutes, ou d\'écrire directement à (.+)\.$/u', $m, $r)) {
        return $LANGUE === 'en' ? 'Several enquiries have just been sent. Please wait a few minutes, or write directly to ' . $r[1] . '.' : 'Ya se han enviado varias solicitudes. Espere unos minutos o escriba directamente a ' . $r[1] . '.';
    }
    if (preg_match('/^L\'envoi n\'a pas pu se faire\. Merci d\'écrire directement à (.+) ou d\'appeler le 06 17 86 02 12\.$/u', $m, $r)) {
        return $LANGUE === 'en' ? 'The enquiry could not be sent. Please write directly to ' . $r[1] . ' or call +33 6 17 86 02 12.' : 'No se ha podido enviar la solicitud. Escriba directamente a ' . $r[1] . ' o llame al +33 6 17 86 02 12.';
    }
    return $m;
}

function repondre(int $code, bool $ok, string $message): never
{
    $message = traduire($message);
    http_response_code($code);
    echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function champ(string $nom, int $max, bool $multiligne = false): string
{
    $v = $_POST[$nom] ?? '';
    if (!is_string($v)) return '';
    $v = str_replace("\0", '', trim($v));
    if (!$multiligne) $v = preg_replace('/[\r\n\t]+/u', ' ', $v) ?? '';
    return trim($v);
}

function journal(string $texte): void
{
    error_log('[LIMART] ' . $texte);
}

/* ---------- 1. Contrôles ---------- */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    repondre(405, false, 'Méthode non autorisée.');
}

// Refuse les envois venant d'un autre site.
$origine = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origine !== '') {
    $hoteOrigine = strtolower((string)parse_url($origine, PHP_URL_HOST));
    $hoteSite = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    if ($hoteOrigine !== $hoteSite) repondre(403, false, 'Envoi refusé.');
}

// Piège à robots : champ invisible pour les humains.
if (champ('site_web', 200) !== '') {
    repondre(200, true, 'Merci, votre demande a bien été envoyée. Nous revenons vers vous personnellement.');
}

$nom    = champ('nom', 1000);
$email  = champ('email', 1000);
$tel    = champ('tel', 1000);
$oeuvre = champ('oeuvre', 1000);
$msg    = champ('msg', 100000, true);

if ($nom === '' || $email === '') {
    repondre(422, false, 'Merci d\'indiquer votre nom et votre adresse e-mail.');
}
if (mb_strlen($nom) > 120 || mb_strlen($email) > 160 || mb_strlen($tel) > 40 || mb_strlen($oeuvre) > 120) {
    repondre(422, false, 'Un des champs est trop long.');
}
if (mb_strlen($msg) > 5000) {
    repondre(422, false, 'Le message est trop long (5 000 caractères au maximum).');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    repondre(422, false, 'L\'adresse e-mail ne semble pas valide.');
}
if ($tel !== '' && !preg_match('/^[0-9 +().\-]{6,40}$/', $tel)) {
    repondre(422, false, 'Le numéro de téléphone ne semble pas valide.');
}
if ($oeuvre === '' || $oeuvre === 'Choisir une œuvre') $oeuvre = 'Non précisée';

/* ---------- 2. Base de données ---------- */

$db = null;
$id = null;
$ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|limart');
$maintenant = date('Y-m-d H:i:s');

try {
    $c = $CFG['db'];
    $db = new PDO(
        "mysql:host={$c['hote']};port={$c['port']};dbname={$c['nom']};charset=utf8mb4",
        $c['utilisateur'],
        $c['mot_de_passe'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
    );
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

    // Anti-spam : nombre de demandes de ce visiteur sur 10 minutes.
    $q = $db->prepare('SELECT COUNT(*) FROM demandes WHERE ip_hash = ? AND recue_le > ?');
    $q->execute([$ipHash, date('Y-m-d H:i:s', time() - 600)]);
    if ((int)$q->fetchColumn() >= (int)($CFG['limite_10_min'] ?? 5)) {
        repondre(429, false, 'Plusieurs demandes viennent déjà d\'être envoyées. Merci de patienter quelques minutes, ou d\'écrire directement à ' . $CFG['destinataire'] . '.');
    }

    $q = $db->prepare('INSERT INTO demandes (recue_le, nom, email, telephone, oeuvre, message, ip_hash) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $q->execute([$maintenant, $nom, $email, $tel, $oeuvre, $msg, $ipHash]);
    $id = (int)$db->lastInsertId();
} catch (Throwable $e) {
    journal('Base de données indisponible : ' . $e->getMessage());
    $db = null;
}

/* ---------- 3. E-mail ---------- */

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function entete(string $s): string
{
    return '=?UTF-8?B?' . base64_encode($s) . '?=';
}

$reference = $id ? 'n° ' . $id : 'sans numéro (base indisponible)';
$dateLisible = date('d/m/Y à H:i');
$telAffiche = $tel !== '' ? $tel : 'non indiqué';
$msgAffiche = $msg !== '' ? $msg : '(aucun message)';
$sujet = "Nouvelle demande LIMART : $oeuvre ($nom)";

$langueAffichee = ['en' => 'anglais (répondre en anglais)', 'fr' => 'français', 'es' => 'espagnol (répondre en espagnol)'][$LANGUE];
$texte = "Nouvelle demande reçue depuis le site LIMART\n\n"
    . "Nom : $nom\nE-mail : $email\nTéléphone : $telAffiche\nŒuvre concernée : $oeuvre\nLangue du visiteur : $langueAffichee\nReçue le : $dateLisible\n\n"
    . "Message :\n$msgAffiche\n\n"
    . "Pour répondre, cliquez sur « Répondre » : la réponse ira directement au client.\nDemande $reference\n";

$ligne = fn(string $k, string $v) =>
    '<tr><td style="padding:10px 0;border-bottom:1px solid #e6e6e6;color:#6b6b6b;font-size:13px;width:160px">' . $k . '</td>'
    . '<td style="padding:10px 0;border-bottom:1px solid #e6e6e6;font-size:15px">' . $v . '</td></tr>';

$html = '<!DOCTYPE html><html lang="fr"><body style="margin:0;background:#f6f6f6;font-family:Helvetica,Arial,sans-serif;color:#0a0a0a">'
    . '<div style="max-width:600px;margin:0 auto;background:#fff;padding:40px 36px">'
    . '<div style="font-family:Georgia,serif;font-size:26px;letter-spacing:.18em">LIMART</div>'
    . '<p style="font-family:Georgia,serif;font-style:italic;font-size:20px;margin:24px 0 28px">Nouvelle demande : ' . h($oeuvre) . '</p>'
    . '<table style="width:100%;border-collapse:collapse;border-top:1px solid #e6e6e6">'
    . $ligne('Nom', h($nom))
    . $ligne('E-mail', '<a href="mailto:' . h($email) . '" style="color:#0a0a0a">' . h($email) . '</a>')
    . $ligne('Téléphone', h($telAffiche))
    . $ligne('Langue du visiteur', h($langueAffichee))
    . $ligne('Œuvre concernée', h($oeuvre))
    . $ligne('Reçue le', h($dateLisible))
    . '</table>'
    . '<p style="color:#6b6b6b;font-size:13px;margin:28px 0 8px">Message</p>'
    . '<div style="font-size:15px;line-height:1.6;white-space:pre-wrap">' . h($msgAffiche) . '</div>'
    . '<p style="color:#6b6b6b;font-size:12px;margin:36px 0 0">Cliquez sur « Répondre » : la réponse ira directement au client. Demande ' . h($reference) . '</p>'
    . '</div></body></html>';

$smtp = $CFG['smtp'] ?? [];
$utiliseSmtp = !empty($smtp['hote']) && ($smtp['utilisateur'] ?? '') !== 'A_REMPLIR';
$domaine = preg_replace(['/:\d+$/', '/^www\./i'], '', $_SERVER['HTTP_HOST'] ?? 'localhost');
$expediteur = $utiliseSmtp && !empty($smtp['utilisateur']) && str_contains($smtp['utilisateur'], '@')
    ? $smtp['utilisateur']
    : 'no-reply@' . $domaine;
$destinataire = $CFG['destinataire'];

$frontiere = 'limart-' . bin2hex(random_bytes(8));
$entetes = [
    'Date: ' . date('r'),
    'From: ' . entete('Site LIMART') . " <$expediteur>",
    "To: <$destinataire>",
    'Reply-To: ' . entete($nom) . " <$email>",
    'Subject: ' . entete($sujet),
    'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domaine . '>',
    'MIME-Version: 1.0',
    "Content-Type: multipart/alternative; boundary=\"$frontiere\"",
];
$corps = "--$frontiere\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
    . chunk_split(base64_encode($texte))
    . "--$frontiere\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
    . chunk_split(base64_encode($html))
    . "--$frontiere--\r\n";

/** Envoi SMTP minimal (SSL, STARTTLS ou sans chiffrement), avec authentification. */
function envoyerSmtp(array $s, string $de, string $a, string $donnees): void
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

$envoye = false;
$erreurEnvoi = '';
try {
    if ($utiliseSmtp) {
        envoyerSmtp($smtp, $expediteur, $destinataire, implode("\r\n", $entetes) . "\r\n\r\n" . $corps);
    } else {
        // Envoi PHP simple : mail() ajoute lui-même To et Subject.
        $autres = array_filter($entetes, fn($l) => !preg_match('/^(To|Subject):/', $l));
        if (!mail($destinataire, entete($sujet), $corps, implode("\r\n", $autres), '-f' . $expediteur)) {
            throw new RuntimeException('La fonction mail() a échoué');
        }
    }
    $envoye = true;
} catch (Throwable $e) {
    $erreurEnvoi = $e->getMessage();
    journal('Échec de l\'envoi de l\'e-mail : ' . $erreurEnvoi);
}

/* ---------- 4. Résultat ---------- */

if ($db && $id) {
    try {
        $q = $db->prepare('UPDATE demandes SET statut = ?, erreur = ? WHERE id = ?');
        $q->execute([$envoye ? 'envoyee' : 'erreur', $envoye ? null : mb_substr($erreurEnvoi, 0, 500), $id]);
    } catch (Throwable $e) {
        journal('Mise à jour du statut impossible : ' . $e->getMessage());
    }
}

if (!$envoye && !$id) {
    repondre(500, false, 'L\'envoi n\'a pas pu se faire. Merci d\'écrire directement à ' . $destinataire . ' ou d\'appeler le 06 17 86 02 12.');
}

// La demande est enregistrée et/ou envoyée : elle ne sera pas perdue.
repondre(200, true, 'Merci, votre demande a bien été envoyée. Nous revenons vers vous personnellement.');

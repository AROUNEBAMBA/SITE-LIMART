<?php
/*
 * LIMART : espace administrateur des œuvres (adresse : votre-site/admin/).
 * Sécurité à double authentification (2FA) :
 *   1. Adresse e-mail administrateur + mot de passe (config.php)
 *   2. Code à 6 chiffres de l'application d'authentification du téléphone
 *      (Google Authenticator, Microsoft Authenticator…), ou un code de secours à usage unique.
 * Mise en place de l'application : npm run activer-2fa (voir README).
 */
declare(strict_types=1);
require __DIR__ . '/../noyau/commun.php';
require __DIR__ . '/../noyau/certificat.php';
const LIMART_ADMIN = true; // autorise l'inclusion des fichiers du registre

header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data: blob:; media-src 'self' blob:; script-src 'self' 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('limart_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

const DUREE_SESSION = 2 * 3600;
const DUREE_ETAPE2 = 300;      // temps laissé pour saisir le code après le mot de passe : 5 minutes
const ESSAIS_MAX = 5;          // tentatives ratées (identifiants ou code)…
const ESSAIS_FENETRE = 900;    // …sur 15 minutes avant blocage IP

$adminEmail = admin_email();
$motDePasse = (string)(config()['admin_mot_de_passe'] ?? '');
$mdpValide = $motDePasse !== '' && $motDePasse !== 'A_REMPLIR'
    && (str_starts_with($motDePasse, '$2y$') || str_starts_with($motDePasse, '$2a$') || str_starts_with($motDePasse, '$argon2') || mb_strlen($motDePasse) >= 10);
$appli2fa = totp_secret() !== null;
$adminActif = $mdpValide && $appli2fa && filter_var($adminEmail, FILTER_VALIDATE_EMAIL) !== false;

function ua_hash(): string
{
    return hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? '') . '|limart-ua');
}

function connecte(): bool
{
    return !empty($_SESSION['admin'])
        && ($_SESSION['vu'] ?? 0) > time() - DUREE_SESSION
        && hash_equals((string)($_SESSION['ua_hash'] ?? ''), ua_hash());
}

function en_attente_2fa(): bool
{
    return !empty($_SESSION['etape2_exp'])
        && $_SESSION['etape2_exp'] > time()
        && hash_equals((string)($_SESSION['ua_hash'] ?? ''), ua_hash());
}

function nettoyer_2fa(): void
{
    unset($_SESSION['etape2_exp']);
}

function jeton(): string
{
    return $_SESSION['jeton'] ??= bin2hex(random_bytes(32));
}

function aller(string $url, ?string $message = null, bool $erreur = false): never
{
    if ($message !== null) $_SESSION['flash'] = [$message, $erreur];
    header('Location: ' . $url, true, 303);
    exit;
}

function champ(string $nom, int $max): string
{
    $v = $_POST[$nom] ?? '';
    $v = is_string($v) ? trim(str_replace("\0", '', $v)) : '';
    return mb_substr($v, 0, $max);
}

// Lien d'une affiche : vide, ou une adresse web (https://…). « www.exemple.com » reçoit https:// devant.
function lien_web(): string
{
    $v = champ('lien', 500);
    if ($v === '') return '';
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $v)) $v = 'https://' . $v;
    $s = strtolower((string)parse_url($v, PHP_URL_SCHEME));
    if (!filter_var($v, FILTER_VALIDATE_URL) || !in_array($s, ['http', 'https'], true) || !parse_url($v, PHP_URL_HOST)) {
        throw new RuntimeException('Le lien n\'est pas valable : écrivez une adresse web, par exemple https://www.exemple.com');
    }
    return $v;
}

// Photo et vidéo envoyées ensemble (champs du formulaire) : chaque fichier est reconnu à son contenu.
// Rend ['photo' => [fichier, largeur, hauteur] ou null, 'video' => fichier ou null] ; en cas d'erreur, rien n'est gardé.
function medias_envoyes(array $champs, string $prefixe): array
{
    $r = ['photo' => null, 'video' => null];
    try {
        foreach ($champs as $nom => $parDefaut) {
            $f = $_FILES[$nom] ?? [];
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            $sorte = $parDefaut;
            if (($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name'] ?? '')) {
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
                if (isset(VIDEO_TYPES[$mime])) $sorte = 'video';
                elseif (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) $sorte = 'photo';
            }
            if ($r[$sorte] !== null) throw new RuntimeException($sorte === 'video' ? 'Une seule vidéo à la fois : mettez la photo dans « Photo ».' : 'Une seule photo à la fois : mettez la vidéo dans « Vidéo ».');
            $r[$sorte] = $sorte === 'video' ? enregistrer_video($f, DOSSIER_PUB, $prefixe) : enregistrer_photo($f, $prefixe, DOSSIER_PUB);
        }
    } catch (RuntimeException $e) {
        if ($r['photo']) supprimer_photo($r['photo'][0]);
        if ($r['video']) supprimer_photo($r['video']);
        throw $e;
    }
    return $r;
}

function ip_bloquee(PDO $db): bool
{
    $q = $db->prepare('SELECT COUNT(*) FROM connexions_admin WHERE ip_hash = ? AND quand > ?');
    $q->execute([ip_hash(), date('Y-m-d H:i:s', time() - ESSAIS_FENETRE)]);
    return (int)$q->fetchColumn() >= ESSAIS_MAX;
}

function noter_echec_ip(PDO $db): void
{
    $db->prepare('INSERT INTO connexions_admin (ip_hash, quand) VALUES (?, ?)')->execute([ip_hash(), date('Y-m-d H:i:s')]);
}

function finaliser_connexion(PDO $db, string $methode): void
{
    $db->prepare('DELETE FROM connexions_admin WHERE ip_hash = ?')->execute([ip_hash()]);
    nettoyer_2fa();
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    $_SESSION['vu'] = time();
    $_SESSION['ua_hash'] = ua_hash();
    $_SESSION['jeton'] = bin2hex(random_bytes(32));
    journal_admin('Connexion réussie', $methode);
}

/** Accepte le code de l'application une seule fois (un code déjà utilisé, même encore affiché, est refusé). */
function consommer_code_appli(PDO $db, int $pas): bool
{
    $maintenant = date('Y-m-d H:i:s');
    $db->prepare("INSERT IGNORE INTO securite_admin (cle, valeur, quand) VALUES ('dernier_code_appli', '0', ?)")->execute([$maintenant]);
    $q = $db->prepare("UPDATE securite_admin SET valeur = ?, quand = ? WHERE cle = 'dernier_code_appli' AND CAST(valeur AS UNSIGNED) < ?");
    $q->execute([(string)$pas, $maintenant, $pas]);
    return $q->rowCount() === 1;
}

/** Marque le code de secours comme utilisé ; false s'il l'était déjà. */
function consommer_code_secours(PDO $db, string $empreinte): bool
{
    try {
        $db->prepare('INSERT INTO securite_admin (cle, valeur, quand) VALUES (?, ?, ?)')
            ->execute(['secours_' . $empreinte, 'utilise', date('Y-m-d H:i:s')]);
        return true;
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) === 1062) return false; // déjà présent : code déjà utilisé
        throw $e;
    }
}

function codes_secours_restants(PDO $db): int
{
    $total = 0;
    $q = $db->prepare('SELECT COUNT(*) FROM securite_admin WHERE cle = ?');
    foreach ((array)(config()['admin_codes_secours'] ?? []) as $e) {
        if (!is_string($e)) continue;
        $q->execute(['secours_' . strtolower($e)]);
        if ((int)$q->fetchColumn() === 0) $total++;
    }
    return $total;
}

$page = $_GET['page'] ?? 'liste';
$erreurForm = null;

/* ---------- Actions (formulaires envoyés) ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    // Le formulaire envoyé dépasse la taille autorisée par le serveur.
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        aller('./' . (in_array($_GET['page'] ?? '', ['publicite', 'univers'], true) ? '?page=' . $_GET['page'] : ''), 'Le fichier (photo ou vidéo) est trop lourd pour le serveur. Essayez un fichier plus léger.', true);
    }
    if (!hash_equals(jeton(), (string)($_POST['jeton'] ?? ''))) {
        http_response_code(400);
        aller('./', 'Session expirée, merci de recommencer.', true);
    }

    if ($action === 'connexion') {
        if (!$adminActif) aller('./');
        $db = db();
        if (ip_bloquee($db)) {
            aller('./', 'Trop de tentatives. Réessayez dans 15 minutes.', true);
        }
        $emailSaisi = mb_strtolower(champ('email', 160), 'UTF-8');
        $emailOk = $emailSaisi !== '' && hash_equals($adminEmail, $emailSaisi);
        $mdpOk = verifier_mot_de_passe_admin((string)($_POST['mot_de_passe'] ?? ''), $motDePasse);

        if (!$emailOk || !$mdpOk) {
            noter_echec_ip($db);
            journal_admin('Échec étape 1', $emailOk ? 'Mot de passe incorrect' : 'Adresse e-mail non autorisée');
            usleep(400000);
            aller('./', 'Identifiants incorrects.', true);
        }

        session_regenerate_id(true);
        $_SESSION['etape2_exp'] = time() + DUREE_ETAPE2;
        $_SESSION['ua_hash'] = ua_hash();
        $_SESSION['jeton'] = bin2hex(random_bytes(32));
        aller('./');
    }

    if ($action === 'verifier_code') {
        if (!$adminActif || !en_attente_2fa()) {
            nettoyer_2fa();
            aller('./', 'Le temps de vérification est écoulé. Merci de vous reconnecter.', true);
        }
        $db = db();
        if (ip_bloquee($db)) {
            nettoyer_2fa();
            aller('./', 'Trop de tentatives. Réessayez dans 15 minutes.', true);
        }
        $saisi = champ('code', 40);
        $chiffres = preg_replace('/\D+/', '', $saisi) ?? '';
        $estCodeAppli = preg_match('/^[\d\s]+$/', $saisi) === 1;

        if ($estCodeAppli) {
            $pas = strlen($chiffres) === 6 ? totp_verifier($chiffres) : null;
            if ($pas !== null && consommer_code_appli($db, $pas)) {
                finaliser_connexion($db, 'Code de l\'application');
                aller('./', 'Connexion sécurisée réussie.');
            }
            $raison = $pas !== null ? 'Code déjà utilisé' : 'Code de l\'application incorrect';
        } else {
            $empreinte = code_secours_valide($saisi);
            if ($empreinte !== null && consommer_code_secours($db, $empreinte)) {
                finaliser_connexion($db, 'Code de secours');
                $reste = codes_secours_restants($db);
                aller('./', "Connexion réussie avec un code de secours. Ce code ne fonctionnera plus. Il vous reste $reste code(s) de secours.");
            }
            $raison = $empreinte !== null ? 'Code de secours déjà utilisé' : 'Code de secours incorrect';
        }

        noter_echec_ip($db);
        journal_admin('Échec étape 2', $raison);
        usleep(400000);
        if (ip_bloquee($db)) {
            nettoyer_2fa();
            aller('./', 'Trop de tentatives. Réessayez dans 15 minutes.', true);
        }
        aller('./', $raison === 'Code déjà utilisé'
            ? 'Ce code vient déjà d\'être utilisé. Attendez le code suivant dans l\'application (quelques secondes).'
            : 'Code incorrect. Vérifiez le code affiché dans l\'application LIMART de votre téléphone.', true);
    }

    if ($action === 'annuler_2fa') {
        nettoyer_2fa();
        aller('./');
    }

    if (!connecte()) aller('./', 'Merci de vous connecter.', true);
    $_SESSION['vu'] = time();
    $db = db();
    $id = (int)($_POST['id'] ?? 0);

    if (str_starts_with($action, 'registre_')) require __DIR__ . '/registre-actions.php';

    if ($action === 'deconnexion') {
        journal_admin('Déconnexion');
        $_SESSION = [];
        session_regenerate_id(true);
        aller('./', 'Vous êtes déconnecté.');
    }

    if ($action === 'pub_enregistrer') {
        $q = $db->query('SELECT * FROM publicite WHERE id = 1');
        $avant = $q->fetch() ?: null;
        // Photo, vidéo, titre, texte et lien vont ensemble : chacun est facultatif, il en faut au moins un.
        $titre = champ('titre', 120);
        $texte = mb_substr(str_replace("\r\n", "\n", champ('texte', 1000)), 0, 1000);
        $actif = isset($_POST['actif']) ? 1 : 0;
        $fichier = $avant && !isset($_POST['retirer_photo']) ? $avant['fichier'] : '';
        $largeur = $fichier !== '' ? (int)$avant['largeur'] : 0;
        $hauteur = $fichier !== '' ? (int)$avant['hauteur'] : 0;
        $video = $avant && !isset($_POST['retirer_video']) ? $avant['video'] : '';
        $lien = '';
        try {
            $lien = lien_web();
            $m = medias_envoyes(['fichier' => 'photo', 'video' => 'video'], 'pub');
            if ($m['photo']) [$fichier, $largeur, $hauteur] = $m['photo'];
            if ($m['video']) $video = $m['video'];
            if ($fichier === '' && $video === '' && $titre === '' && $texte === '') throw new RuntimeException('Ajoutez au moins un titre, un texte, une photo ou une vidéo.');
        } catch (RuntimeException $e) {
            $erreurForm = $e->getMessage();
            $page = 'publicite';
            $valeursPub = ['titre' => $titre, 'texte' => $texte, 'lien' => champ('lien', 500), 'actif' => $actif, 'fichier' => $avant['fichier'] ?? '', 'video' => $avant['video'] ?? ''];
        }
        if (!$erreurForm) {
            $type = $video !== '' ? 'video' : ($fichier !== '' ? 'photo' : 'texte');
            $db->prepare('INSERT INTO publicite (id, type, titre, texte, fichier, video, lien, largeur, hauteur, actif, modifie_le) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                          ON DUPLICATE KEY UPDATE type = VALUES(type), titre = VALUES(titre), texte = VALUES(texte), fichier = VALUES(fichier), video = VALUES(video), lien = VALUES(lien),
                          largeur = VALUES(largeur), hauteur = VALUES(hauteur), actif = VALUES(actif), modifie_le = VALUES(modifie_le)')
               ->execute([$type, $titre, $texte, $fichier, $video, $lien, $largeur, $hauteur, $actif, date('Y-m-d H:i:s')]);
            if ($avant && $avant['fichier'] !== '' && $avant['fichier'] !== $fichier) supprimer_photo($avant['fichier']);
            if ($avant && $avant['video'] !== '' && $avant['video'] !== $video) supprimer_photo($avant['video']);
            $contenu = array_filter([$fichier !== '' ? 'photo' : '', $video !== '' ? 'vidéo' : '', $titre !== '' || $texte !== '' ? 'texte' : '', $lien !== '' ? 'lien' : '']);
            journal_admin('Publicité enregistrée', ucfirst(implode(' + ', $contenu)) . ($actif ? ', affichée' : ', masquée'));
            aller('./?page=publicite', $actif ? 'La publicité est enregistrée et affichée sur le site.' : 'La publicité est enregistrée (masquée : elle n\'apparaît pas sur le site).');
        }
    }

    if ($action === 'pub_supprimer') {
        $avant = $db->query('SELECT fichier, video FROM publicite WHERE id = 1')->fetch();
        if ($avant) {
            $db->exec('DELETE FROM publicite WHERE id = 1');
            if ($avant['fichier'] !== '') supprimer_photo($avant['fichier']);
            if ($avant['video'] !== '') supprimer_photo($avant['video']);
            journal_admin('Publicité supprimée');
        }
        aller('./?page=publicite', 'La publicité a été supprimée du site.');
    }

    // Photos de l'affiche (publicité) : petites sur le site, agrandies au clic avec leur description.
    if ($action === 'affiche_ajouter') {
        $titre = champ('titre', 120);
        $description = str_replace("\r\n", "\n", champ('description', 2000));
        try {
            if ((int)$db->query('SELECT COUNT(*) FROM publicite_photos')->fetchColumn() >= AFFICHE_MAX) throw new RuntimeException('Vous avez atteint ' . AFFICHE_MAX . ' photos sur l\'affiche : supprimez-en une avant d\'en ajouter.');
            // Photo, vidéo, texte et lien ensemble dans un même élément : chacun est facultatif.
            $lien = lien_web();
            $vide = fn($n) => ($_FILES[$n]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE;
            if ($vide('fichier') && $vide('video') && $titre === '' && $description === '') throw new RuntimeException('Choisissez une photo ou une vidéo, ou écrivez un texte.');
            $m = medias_envoyes(['fichier' => 'photo', 'video' => 'video'], 'affiche');
            [$fichier, $l, $h] = $m['photo'] ?? ['', 0, 0];
            $video = $m['video'] ?? '';
            $type = $video !== '' ? 'video' : ($fichier !== '' ? 'photo' : 'texte');
            $ordre = (int)$db->query('SELECT COALESCE(MAX(ordre), 0) + 10 FROM publicite_photos')->fetchColumn();
            $db->prepare('INSERT INTO publicite_photos (type, fichier, video, lien, titre, description, largeur, hauteur, ordre, cree_le) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
               ->execute([$type, $fichier, $video, $lien, $titre, $description, $l, $h, $ordre]);
            $contenu = array_filter([$fichier !== '' ? 'photo' : '', $video !== '' ? 'vidéo' : '', $titre !== '' || $description !== '' ? 'texte' : '', $lien !== '' ? 'lien' : '']);
            journal_admin('Affiche : ' . implode(' + ', $contenu) . ' ajouté', $titre !== '' ? '« ' . mb_substr($titre, 0, 60) . ' »' : '');
            aller('./?page=publicite#photos-affiche', 'C\'est ajouté à l\'affiche du site (la petite barre tout en haut). Un clic dessus l\'agrandit avec sa description.');
        } catch (RuntimeException $e) {
            aller('./?page=publicite#photos-affiche', $e->getMessage(), true);
        }
    }

    if ($action === 'affiche_modifier' && $id) {
        try { $lien = lien_web(); } catch (RuntimeException $e) { aller('./?page=publicite#affiche-' . $id, $e->getMessage(), true); }
        $db->prepare('UPDATE publicite_photos SET titre = ?, description = ?, lien = ? WHERE id = ?')
           ->execute([champ('titre', 120), str_replace("\r\n", "\n", champ('description', 2000)), $lien, $id]);
        journal_admin('Affiche : description modifiée', '#' . $id);
        aller('./?page=publicite#affiche-' . $id, 'Le texte de la photo est enregistré.');
    }

    if ($action === 'affiche_supprimer' && $id) {
        $q = $db->prepare('SELECT fichier, video FROM publicite_photos WHERE id = ?');
        $q->execute([$id]);
        if ($m = $q->fetch()) {
            $db->prepare('DELETE FROM publicite_photos WHERE id = ?')->execute([$id]);
            if ($m['fichier'] !== '') supprimer_photo($m['fichier']);
            if ($m['video'] !== '') supprimer_photo($m['video']);
            journal_admin('Affiche : photo supprimée', '#' . $id);
        }
        aller('./?page=publicite#photos-affiche', 'La photo a été retirée de l\'affiche et effacée.');
    }

    if (($action === 'affiche_monter' || $action === 'affiche_descendre') && $id) {
        $ids = $db->query('SELECT id FROM publicite_photos ORDER BY ordre, id')->fetchAll(PDO::FETCH_COLUMN);
        $i = array_search($id, array_map('intval', $ids), true);
        $k2 = $action === 'affiche_monter' ? $i - 1 : $i + 1;
        if ($i !== false && isset($ids[$k2])) {
            [$ids[$i], $ids[$k2]] = [$ids[$k2], $ids[$i]];
            $u = $db->prepare('UPDATE publicite_photos SET ordre = ? WHERE id = ?');
            foreach ($ids as $k => $v) $u->execute([($k + 1) * 10, $v]);
        }
        aller('./?page=publicite#affiche-' . $id);
    }

    // L'univers de l'artiste : photos et vidéos en miniature sur l'accueil.
    if ($action === 'univers_ajouter') {
        $titre = champ('titre', 120);
        try {
            if ((int)$db->query('SELECT COUNT(*) FROM univers')->fetchColumn() >= UNIVERS_MAX) throw new RuntimeException('Vous avez atteint ' . UNIVERS_MAX . ' photos et vidéos : supprimez-en une avant d\'en ajouter.');
            $f = $_FILES['fichier'] ?? [];
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choisissez une photo ou une vidéo.');
            $estVideo = ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name'] ?? '') && isset(VIDEO_TYPES[(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name'])]);
            if ($estVideo) { $fichier = enregistrer_video($f, DOSSIER_UNIVERS, 'univers'); $l = $h = 0; }
            else [$fichier, $l, $h] = enregistrer_photo($f, 'univers', DOSSIER_UNIVERS);
            $ordre = (int)$db->query('SELECT COALESCE(MAX(ordre), 0) + 10 FROM univers')->fetchColumn();
            $db->prepare('INSERT INTO univers (type, fichier, titre, largeur, hauteur, ordre, cree_le) VALUES (?, ?, ?, ?, ?, ?, NOW())')
               ->execute([$estVideo ? 'video' : 'photo', $fichier, $titre, $l, $h, $ordre]);
            journal_admin('Univers : ajout', ($estVideo ? 'Vidéo' : 'Photo') . ($titre !== '' ? ' « ' . mb_substr($titre, 0, 60) . ' »' : ''));
            aller('./?page=univers', ($estVideo ? 'La vidéo' : 'La photo') . ' est ajoutée à « L\'univers de l\'artiste » sur l\'accueil du site.');
        } catch (RuntimeException $e) {
            aller('./?page=univers', $e->getMessage(), true);
        }
    }

    if ($action === 'univers_supprimer' && $id) {
        $q = $db->prepare('SELECT fichier, type FROM univers WHERE id = ?');
        $q->execute([$id]);
        if ($m = $q->fetch()) {
            $db->prepare('DELETE FROM univers WHERE id = ?')->execute([$id]);
            supprimer_photo($m['fichier']);
            journal_admin('Univers : suppression', $m['type'] === 'video' ? 'Vidéo' : 'Photo');
        }
        aller('./?page=univers', 'Le fichier a été retiré du site et effacé.');
    }

    if (($action === 'univers_monter' || $action === 'univers_descendre') && $id) {
        $ids = $db->query('SELECT id FROM univers ORDER BY ordre, id')->fetchAll(PDO::FETCH_COLUMN);
        $i = array_search($id, array_map('intval', $ids), true);
        $j = $action === 'univers_monter' ? $i - 1 : $i + 1;
        if ($i !== false && isset($ids[$j])) {
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
            $u = $db->prepare('UPDATE univers SET ordre = ? WHERE id = ?');
            foreach ($ids as $k => $v) $u->execute([($k + 1) * 10, $v]);
        }
        aller('./?page=univers#univers-' . $id);
    }

    if ($action === 'message_traite' && $id) {
        $db->prepare('UPDATE demandes SET traitee = 1 - traitee WHERE id = ?')->execute([$id]);
        aller('./?page=messages#message-' . $id);
    }

    if ($action === 'message_supprimer' && $id) {
        $q = $db->prepare('SELECT nom FROM demandes WHERE id = ?');
        $q->execute([$id]);
        if (($nom = $q->fetchColumn()) !== false) {
            $db->prepare('DELETE FROM demandes WHERE id = ?')->execute([$id]);
            journal_admin('Message supprimé', (string)$nom);
            aller('./?page=messages', 'Le message de ' . $nom . ' a été supprimé.');
        }
        aller('./?page=messages');
    }

    if ($action === 'enregistrer') {
        $o = [
            'titre' => champ('titre', 120),
            'dimensions' => champ('dimensions', 60),
            'creation' => champ('creation', 80),
            'technique' => champ('technique', 80) ?: 'Peinture sur toile',
            'prix' => champ('prix', 40),
            'texte' => champ('texte', 5000),
            'description_image' => champ('description_image', 255),
            'visible' => isset($_POST['visible']) ? 1 : 0,
            'vente' => ($_POST['vente'] ?? '') === 'vendu' ? 'vendu' : 'en_vente',
        ];
        $existante = null;
        if ($id) {
            $q = $db->prepare('SELECT * FROM oeuvres WHERE id = ?');
            $q->execute([$id]);
            $existante = $q->fetch() ?: null;
            if (!$existante) aller('./', 'Œuvre introuvable.', true);
        }
        $photoEnvoyee = ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

        try {
            if ($o['titre'] === '') throw new RuntimeException('Le titre est obligatoire.');
            if (!$existante && !$photoEnvoyee) throw new RuntimeException('La photo est obligatoire pour une nouvelle œuvre.');
            $slug = $existante['slug'] ?? creer_slug($o['titre']);
            $photo = $photoEnvoyee ? enregistrer_photo($_FILES['photo'], $slug) : null;
        } catch (RuntimeException $e) {
            $erreurForm = $e->getMessage();
            $page = 'formulaire';
            $valeurs = $o + ['id' => $id, 'image' => $existante['image'] ?? null];
        }

        if (!$erreurForm) {
            $maintenant = date('Y-m-d H:i:s');
            if ($existante) {
                $sql = 'UPDATE oeuvres SET titre=?, dimensions=?, creation=?, technique=?, prix=?, texte=?, description_image=?, visible=?, vente=?, modifie_le=?';
                $params = [$o['titre'], $o['dimensions'], $o['creation'], $o['technique'], $o['prix'], $o['texte'], $o['description_image'], $o['visible'], $o['vente'], $maintenant];
                if ($photo) { $sql .= ', image=?, largeur=?, hauteur=?'; array_push($params, ...$photo); }
                $params[] = $id;
                $db->prepare($sql . ' WHERE id=?')->execute($params);
                if ($photo) supprimer_photo($existante['image']);
                journal_admin('Œuvre modifiée', $o['titre']);
                aller('./', '« ' . $o['titre'] . ' » a été mise à jour.');
            }
            $ordre = (int)$db->query('SELECT COALESCE(MAX(ordre), 0) + 10 FROM oeuvres')->fetchColumn();
            $db->prepare('INSERT INTO oeuvres (slug, titre, dimensions, creation, technique, prix, texte, description_image, image, largeur, hauteur, ordre, visible, vente, cree_le, modifie_le)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
               ->execute([$slug, $o['titre'], $o['dimensions'], $o['creation'], $o['technique'], $o['prix'], $o['texte'], $o['description_image'], $photo[0], $photo[1], $photo[2], $ordre, $o['visible'], $o['vente'], $maintenant, $maintenant]);
            $nouvelle = (int)$db->lastInsertId(); // lu avant journal_admin(), qui insère sa propre ligne
            journal_admin('Œuvre ajoutée', $o['titre']);
            // Chaque nouvelle œuvre reçoit aussitôt sa fiche au registre LIMART (brouillon à compléter puis valider).
            registre_synchroniser($db);
            $q = $db->prepare('SELECT id FROM registre_oeuvres WHERE oeuvre_id = ?');
            $q->execute([$nouvelle]);
            $_SESSION['registre_a_completer'] = (int)$q->fetchColumn();
            aller('./', '« ' . $o['titre'] . ' » a été ajoutée à la collection. Sa fiche au registre LIMART est prête : complétez-la pour lui attribuer son matricule.');
        }
    }

    if ($action === 'supprimer' && $id) {
        $q = $db->prepare('SELECT titre, image FROM oeuvres WHERE id = ?');
        $q->execute([$id]);
        if ($o = $q->fetch()) {
            // Le registre conserve la fiche (et sa propre copie de la photo) : seule la présence au catalogue public disparaît.
            $db->beginTransaction();
            $q = $db->prepare('SELECT id FROM registre_oeuvres WHERE oeuvre_id = ?');
            $q->execute([$id]);
            if ($fid = (int)$q->fetchColumn()) {
                $db->prepare('UPDATE registre_oeuvres SET oeuvre_id = NULL, modifie_le = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $fid]);
                registre_historique($db, $fid, 'retrait_catalogue', ['titre' => $o['titre']]);
            }
            $db->prepare('DELETE FROM oeuvres WHERE id = ?')->execute([$id]);
            $db->commit();
            supprimer_photo($o['image']);
            journal_admin('Œuvre supprimée', $o['titre']);
            aller('./', '« ' . $o['titre'] . ' » a été retirée du site.');
        }
        aller('./');
    }

    if ($action === 'vente' && $id) {
        $q = $db->prepare('SELECT titre, vente FROM oeuvres WHERE id = ?');
        $q->execute([$id]);
        if ($ov = $q->fetch()) {
            $nouveau = $ov['vente'] === 'vendu' ? 'en_vente' : 'vendu';
            $db->prepare('UPDATE oeuvres SET vente = ?, modifie_le = ? WHERE id = ?')->execute([$nouveau, date('Y-m-d H:i:s'), $id]);
            journal_admin($nouveau === 'vendu' ? 'Œuvre marquée vendue' : 'Œuvre remise en vente', $ov['titre']);
            aller('./', '« ' . $ov['titre'] . ' » est maintenant ' . ($nouveau === 'vendu' ? 'marquée « Vendu »' : '« En vente »') . ' sur le site.');
        }
        aller('./');
    }

    if ($action === 'visible' && $id) {
        $db->prepare('UPDATE oeuvres SET visible = 1 - visible, modifie_le = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $id]);
        aller('./');
    }

    if (($action === 'monter' || $action === 'descendre') && $id) {
        $liste = $db->query('SELECT id FROM oeuvres ORDER BY ordre, id')->fetchAll(PDO::FETCH_COLUMN);
        $i = array_search($id, array_map('intval', $liste), true);
        $j = $action === 'monter' ? $i - 1 : $i + 1;
        if ($i !== false && isset($liste[$j])) {
            [$liste[$i], $liste[$j]] = [$liste[$j], $liste[$i]];
            $q = $db->prepare('UPDATE oeuvres SET ordre = ? WHERE id = ?');
            foreach ($liste as $k => $oid) $q->execute([($k + 1) * 10, $oid]);
        }
        aller('./');
    }

    if (!$erreurForm) aller('./');
}

/* ---------- Affichage ---------- */

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$journal = [];

if ($adminActif && connecte()) {
    $_SESSION['vu'] = time();
    try {
        $db = db();
    } catch (Throwable $e) {
        error_log('[LIMART] admin : ' . $e->getMessage());
        $erreurBase = true;
    }
    if (empty($erreurBase)) {
        if ($page === 'formulaire' && !isset($valeurs)) {
            $id = (int)($_GET['id'] ?? 0);
            $valeurs = ['id' => 0, 'titre' => '', 'dimensions' => '', 'creation' => '', 'technique' => 'Peinture sur toile', 'prix' => '', 'texte' => '', 'description_image' => '', 'visible' => 1, 'vente' => 'en_vente', 'image' => null];
            if ($id) {
                $q = $db->prepare('SELECT * FROM oeuvres WHERE id = ?');
                $q->execute([$id]);
                $valeurs = $q->fetch() ?: aller('./', 'Œuvre introuvable.', true);
            }
        }
        $oeuvres = $db->query('SELECT * FROM oeuvres ORDER BY ordre, id')->fetchAll();
        $fichesCatalogue = $db->query('SELECT oeuvre_id, id, matricule FROM registre_oeuvres WHERE oeuvre_id IS NOT NULL')->fetchAll(PDO::FETCH_UNIQUE);
        $nbNouveaux = (int)$db->query('SELECT COUNT(*) FROM demandes WHERE traitee = 0')->fetchColumn();
        if ($page === 'publicite') {
            $pub = $db->query('SELECT * FROM publicite WHERE id = 1')->fetch() ?: null;
            $valeursPub ??= $pub
                ? ['titre' => $pub['titre'], 'texte' => $pub['texte'], 'lien' => $pub['lien'], 'actif' => (int)$pub['actif'], 'fichier' => $pub['fichier'], 'video' => $pub['video']]
                : ['titre' => '', 'texte' => '', 'lien' => '', 'actif' => 1, 'fichier' => '', 'video' => ''];
        }
        if ($page === 'publicite') $photosAffiche = $db->query('SELECT * FROM publicite_photos ORDER BY ordre, id')->fetchAll();
    if ($page === 'univers') {
            $univers = $db->query('SELECT * FROM univers ORDER BY ordre, id')->fetchAll();
        }
        if ($page === 'messages') {
            $messages = $db->query('SELECT id, recue_le, nom, email, telephone, oeuvre, message, traitee FROM demandes ORDER BY traitee, recue_le DESC, id DESC LIMIT 500')->fetchAll();
        }
        if (str_starts_with($page, 'registre')) require __DIR__ . '/registre-donnees.php';
        $aCompleter = (int)($_SESSION['registre_a_completer'] ?? 0);
        unset($_SESSION['registre_a_completer']);
        $journal = $db->query('SELECT quand, evenement, detail FROM journal_admin ORDER BY id DESC LIMIT 10')->fetchAll();
    }
}
$j = h(jeton());
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Espace artiste · LIMART</title>
<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' fill='%230a0a0a'/%3E%3Ctext x='50%25' y='54%25' dominant-baseline='middle' text-anchor='middle' fill='%23ffffff' font-family='Georgia,serif' font-size='40'%3EL%3C/text%3E%3C/svg%3E">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;1,400&family=Inter:wght@300;400;500&display=swap" rel="stylesheet">
<style>
:root{--ink:#0a0a0a;--soft:#6b6b6b;--line:#e6e6e6;--rouge:#a4161a}
*{box-sizing:border-box;min-width:0}
body{margin:0;background:#fafafa;color:var(--ink);font:300 15px/1.6 Inter,Arial,sans-serif}
h1,h2{font-family:"Cormorant Garamond",Georgia,serif;font-weight:400;margin:0}
a{color:inherit}
.wrap{max-width:1040px;margin:0 auto;padding:0 20px}
header{background:#fff;border-bottom:1px solid var(--line)}
header .wrap{display:flex;align-items:center;justify-content:space-between;gap:16px;min-height:64px;flex-wrap:wrap}
.logo{font-family:"Cormorant Garamond",serif;font-size:24px;letter-spacing:.18em;text-decoration:none}
.logo small{font-family:Inter,sans-serif;font-size:12px;letter-spacing:.04em;color:var(--soft);margin-left:10px}
header nav{display:flex;gap:18px;align-items:center;font-size:14px}
main{padding:36px 0 80px}
.btn{display:inline-block;border:1px solid var(--ink);padding:10px 20px;text-decoration:none;font:400 14px Inter,sans-serif;background:#fff;color:var(--ink);cursor:pointer}
.btn:hover,.btn:focus-visible{background:var(--ink);color:#fff}
.btn.noir{background:var(--ink);color:#fff}.btn.noir:hover{background:#333}
.btn.petit{padding:6px 12px;font-size:13px}
.btn:disabled{opacity:.25;cursor:default;pointer-events:none}
.btn.danger{border-color:var(--rouge);color:var(--rouge)}.btn.danger:hover{background:var(--rouge);color:#fff}
.lien{background:none;border:0;padding:0;font:inherit;color:var(--soft);cursor:pointer;text-decoration:underline}
.flash{padding:12px 16px;border:1px solid #b7d7b9;background:#eef7ef;margin-bottom:24px}
.flash.err{border-color:#e2b4b5;background:#fbeeee;color:var(--rouge)}
.tete{display:flex;justify-content:space-between;align-items:end;gap:16px;margin-bottom:24px;flex-wrap:wrap}
.tete h1{font-size:40px}
.tete p{margin:4px 0 0;color:var(--soft)}
.liste{background:#fff;border:1px solid var(--line)}
.ligne{display:grid;grid-template-columns:72px minmax(0,1fr) auto;gap:18px;align-items:center;padding:14px 18px;border-bottom:1px solid var(--line)}
.ligne:last-child{border-bottom:0}
.ligne img,.ligne video{width:72px;height:90px;object-fit:cover;background:#eee;display:block}
.affiche-texte{display:grid;gap:8px}
.affiche-texte input,.affiche-texte textarea{width:100%}
.affiche-texte textarea{min-height:80px}
.affiche-texte .btn{justify-self:start}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}
.ligne.affiche-ligne{align-items:start}
.affiche-medias{display:grid;gap:6px}
.affiche-texte input[name=lien]{margin-top:6px}
.affiche-seul-texte{width:72px;height:90px;display:grid;place-items:center;background:#f1ede6;font-size:12px;letter-spacing:.1em;text-transform:uppercase;color:#555}
.univers-apercu{display:block;max-width:100%;max-height:240px;margin-top:10px;border:1px solid var(--line);background:#fff}
.ligne h2{font-size:24px;line-height:1.1}
.ligne .meta{color:var(--soft);font-size:13px}
.ligne.masquee img,.ligne.masquee h2{opacity:.45}
.badge{display:inline-block;font-size:11px;letter-spacing:.05em;text-transform:uppercase;padding:2px 8px;border:1px solid var(--line);color:var(--soft);margin-left:6px;vertical-align:middle}
.badge.sec{border-color:#b7d7b9;color:#275c2c;background:#eef7ef;margin-left:0}
.actions{display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end}
.actions form{margin:0}
.vide{padding:40px;text-align:center;color:var(--soft)}
.carte{background:#fff;border:1px solid var(--line);padding:32px}
.grille{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:22px 24px}
.full{grid-column:1/-1}
.champ{margin-bottom:18px}
label{display:block;font-size:13px;color:var(--soft);margin-bottom:6px}
input[type=text],input[type=email],input[type=url],input[type=password],select,textarea{width:100%;font:400 15px Inter,sans-serif;color:var(--ink);background:#fff;border:1px solid #cfcfcf;padding:10px 12px;border-radius:0}
input[type=text].code-2fa{font-family:"Cormorant Garamond",Georgia,serif;font-size:32px;letter-spacing:.28em;text-align:center;padding:12px}
input:focus,select:focus,textarea:focus{outline:2px solid var(--ink);outline-offset:-1px}
textarea{min-height:160px;resize:vertical;line-height:1.5}
[hidden]{display:none!important}
.choix-type{border:0;padding:0;margin:0 0 22px;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.choix-type legend{font-size:13px;color:var(--soft);margin-bottom:8px;padding:0}
.type-carte{display:flex;gap:10px;align-items:flex-start;border:1px solid #cfcfcf;padding:14px;cursor:pointer;margin:0;color:var(--ink);font-size:15px}
.type-carte:has(input:checked){border-color:var(--ink);outline:1px solid var(--ink);background:#fafafa}
.type-carte input{margin-top:4px}
.type-carte small{display:block;color:var(--soft);font-size:12px}
.pub-actuel{margin-bottom:12px}
.pub-actuel img,.pub-actuel video,#apercu-pub,#apercu-video{display:block;max-width:100%;max-height:320px;border:1px solid var(--line);background:#000;margin-bottom:6px}
.pub-actuel img,#apercu-pub{background:#fff}
#apercu-pub,#apercu-video{margin-top:10px}
.pub-supprimer{margin-top:16px}
@media(max-width:767.98px){.choix-type{grid-template-columns:minmax(0,1fr)}}
.matricule-liste{font:500 12px Inter,monospace;letter-spacing:.03em;color:var(--ink)}
.matricule-liste.a-faire{color:#8a6100}
.mdp-zone{position:relative}
.mdp-zone input{padding-right:48px}
.voir-mdp{position:absolute;top:0;right:0;height:100%;width:46px;display:flex;align-items:center;justify-content:center;background:none;border:0;color:var(--soft);cursor:pointer}
.voir-mdp:hover,.voir-mdp:focus-visible{color:var(--ink)}
.voir-mdp:focus-visible{outline:2px solid var(--ink);outline-offset:-2px}
.voir-mdp[aria-pressed=true] .barre{display:none}
.pastille{display:inline-block;min-width:20px;padding:0 6px;border-radius:10px;background:var(--rouge);color:#fff;font-size:12px;line-height:20px;text-align:center;font-weight:500}
header nav a[aria-current=page]{color:var(--ink);font-weight:500;text-decoration:none}
.alerte-messages{display:block;text-decoration:none;border-color:#e2c48a;background:#fdf6e7;color:var(--ink)}
.alerte-messages:hover{background:#faecd0}
.message{background:#fff;border:1px solid var(--line);border-left:4px solid var(--rouge);padding:22px 26px;margin-bottom:16px}
.message.traite{border-left-color:var(--line)}
.message-tete{display:flex;justify-content:space-between;align-items:baseline;gap:6px 16px;flex-wrap:wrap}
.message h2{font-size:28px;line-height:1.1}
.message time{font-size:13px;color:var(--soft)}
.badge.nouveau{border-color:var(--rouge);color:#fff;background:var(--rouge)}
.badge.vendu{border-color:var(--ink);color:#fff;background:var(--ink)}
.badge.en-vente{border-color:#b7d7b9;color:#275c2c;background:#eef7ef}
.coord{display:flex;flex-wrap:wrap;gap:8px 32px;margin:14px 0 0}
.coord dt{font-size:12px;color:var(--soft);text-transform:uppercase;letter-spacing:.05em}
.coord dd{margin:0;font-size:16px;font-weight:400;overflow-wrap:anywhere}
.message-texte{white-space:pre-wrap;overflow-wrap:anywhere;margin:16px 0 0;padding:14px 16px;background:#fafafa;border:1px solid var(--line);font-size:15px}
.message-actions{justify-content:flex-start;margin-top:16px}
.aide{font-size:12px;color:var(--soft);margin-top:4px}
.photo{display:flex;gap:18px;align-items:center;flex-wrap:wrap;padding:20px;border:1px dashed #bdbdbd;background:#fafafa;transition:border-color .2s,background .2s}
.photo.survol{border-color:var(--ink);background:#f2f2f2}
.photo img{max-width:180px;max-height:220px;border:1px solid var(--line);background:#fff}
.case{display:flex;gap:10px;align-items:center;font-size:15px;color:var(--ink)}
.case input{width:18px;height:18px}
.boutons{display:flex;gap:12px;margin-top:24px;flex-wrap:wrap;align-items:center}
.connexion{max-width:440px;margin:48px auto}
.connexion h1{font-size:36px;margin:10px 0 8px}
.connexion .sous-titre{font-size:14px;color:var(--soft);margin:0 0 24px;line-height:1.5}
.etapes{display:flex;gap:10px;font-size:12px;color:var(--soft);margin-bottom:22px;padding-bottom:14px;border-bottom:1px solid var(--line)}
.etapes span.actif{color:var(--ink);font-weight:500}
.liens-2fa{display:flex;justify-content:space-between;gap:12px;margin-top:20px;padding-top:16px;border-top:1px solid var(--line);font-size:13px;flex-wrap:wrap}
.journal{margin-top:28px;background:#fff;border:1px solid var(--line);padding:14px 18px}
.journal summary{cursor:pointer;font-size:13px;color:var(--soft);user-select:none}
.journal table{width:100%;border-collapse:collapse;margin-top:12px;font-size:13px}
.journal td{padding:7px 8px;border-top:1px solid var(--line);vertical-align:top}
.journal td.date{color:var(--soft);white-space:nowrap;width:150px}
@media(max-width:767.98px){.ligne{grid-template-columns:56px minmax(0,1fr)}.ligne img{width:56px;height:70px}.actions{grid-column:1/-1;justify-content:flex-start}.grille{grid-template-columns:minmax(0,1fr)}.carte{padding:20px}.journal td.date{white-space:normal;width:auto}}
</style>
</head>
<body>
<header><div class="wrap">
  <a class="logo" href="./">LIMART<small>Espace artiste</small></a>
  <nav>
    <a href="../" target="_blank" rel="noopener">Voir le site ↗</a>
    <?php if ($adminActif && connecte()): ?>
      <a href="./"<?= !in_array($page, ['messages', 'publicite', 'univers'], true) && !str_starts_with($page, 'registre') ? ' aria-current="page"' : '' ?>>Mes œuvres</a>
      <a href="?page=univers"<?= $page === 'univers' ? ' aria-current="page"' : '' ?>>Univers</a>
      <a href="?page=registre"<?= str_starts_with($page, 'registre') ? ' aria-current="page"' : '' ?>>Registre</a>
      <a href="?page=publicite"<?= $page === 'publicite' ? ' aria-current="page"' : '' ?>>Publicité</a>
      <a href="?page=messages"<?= $page === 'messages' ? ' aria-current="page"' : '' ?>>Messages<?php if (!empty($nbNouveaux)): ?> <span class="pastille" aria-label="<?= (int)$nbNouveaux ?> nouveau(x)"><?= (int)$nbNouveaux ?></span><?php endif; ?></a>
      <form method="post" style="margin:0"><input type="hidden" name="jeton" value="<?= $j ?>"><button class="lien" name="action" value="deconnexion">Se déconnecter</button></form>
    <?php endif; ?>
  </nav>
</div></header>

<main><div class="wrap">
<?php if ($flash): ?><div class="flash<?= $flash[1] ? ' err' : '' ?>" role="status"><?= h($flash[0]) ?></div><?php endif; ?>

<?php if (!$adminActif): ?>
  <div class="carte connexion">
    <span class="badge">Configuration requise</span>
    <h1>Espace fermé</h1>
    <?php if (!$appli2fa && $mdpValide): ?>
    <p class="sous-titre">La double authentification par application n'est pas encore installée. Sur l'ordinateur, dans le dossier du site, lancez <code>npm run activer-2fa</code> puis scannez le QR code avec votre téléphone (voir README).</p>
    <?php else: ?>
    <p class="sous-titre">Pour l'ouvrir, renseignez <code>admin_email</code> (adresse valide), <code>admin_mot_de_passe</code> (au moins 10 caractères ou hash <code>password_hash</code>) et <code>admin_totp_secret</code> (<code>npm run activer-2fa</code>) dans <strong>config.php</strong>.</p>
    <?php endif; ?>
  </div>

<?php elseif (!connecte() && en_attente_2fa()): ?>
  <div class="carte connexion">
    <span class="badge sec">Double authentification</span>
    <h1>Code de vérification</h1>
    <div class="etapes">
      <span>1. Identifiants ✓</span>
      <span>→</span>
      <span class="actif">2. Code du téléphone</span>
    </div>
    <p class="sous-titre">Ouvrez l'application d'authentification de votre téléphone (Google Authenticator) et saisissez le code à <strong>6 chiffres</strong> affiché sous <strong>LIMART</strong>. Il change toutes les 30 secondes.</p>
    <form method="post">
      <input type="hidden" name="jeton" value="<?= $j ?>">
      <input type="hidden" name="action" value="verifier_code">
      <div class="champ">
        <label for="code">Code à 6 chiffres</label>
        <input type="text" class="code-2fa" id="code" name="code" autocomplete="one-time-code" maxlength="20" placeholder="000 000" required autofocus>
        <div class="aide">Téléphone perdu ? Saisissez ici l'un de vos codes de secours (ex. ABCD-EFGH-JKLM).</div>
      </div>
      <div class="boutons"><button class="btn noir" type="submit">Valider et entrer</button></div>
    </form>
    <div class="liens-2fa">
      <form method="post" style="margin:0"><input type="hidden" name="jeton" value="<?= $j ?>"><button class="lien" name="action" value="annuler_2fa">Annuler et recommencer</button></form>
    </div>
  </div>

<?php elseif (!connecte()): ?>
  <form class="carte connexion" method="post">
    <span class="badge sec">Accès protégé · 2FA</span>
    <h1>Connexion administrateur</h1>
    <div class="etapes">
      <span class="actif">1. Identifiants</span>
      <span>→</span>
      <span>2. Code du téléphone</span>
    </div>
    <p class="sous-titre">Espace strictement réservé à l'artiste. Après vos identifiants, le code affiché par l'application de votre téléphone vous sera demandé.</p>
    <input type="hidden" name="jeton" value="<?= $j ?>">
    <input type="hidden" name="action" value="connexion">
    <div class="champ">
      <label for="email">Adresse e-mail administrateur</label>
      <input type="email" id="email" name="email" autocomplete="email" maxlength="160" required autofocus>
    </div>
    <div class="champ">
      <label for="mdp">Mot de passe</label>
      <div class="mdp-zone">
        <input type="password" id="mdp" name="mot_de_passe" autocomplete="current-password" required>
        <button type="button" class="voir-mdp" id="voir-mdp" aria-label="Afficher le mot de passe" aria-pressed="false" title="Afficher le mot de passe">
          <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M1.5 12S5.5 5 12 5s10.5 7 10.5 7-4 7-10.5 7S1.5 12 1.5 12z"/><circle cx="12" cy="12" r="3"/><line class="barre" x1="3" y1="3" x2="21" y2="21"/></svg>
        </button>
      </div>
      <script>
      (() => {
        const champ = document.getElementById('mdp'), b = document.getElementById('voir-mdp');
        b.addEventListener('click', () => {
          const visible = champ.type === 'password';
          champ.type = visible ? 'text' : 'password';
          b.setAttribute('aria-pressed', String(visible));
          b.setAttribute('aria-label', visible ? 'Masquer le mot de passe' : 'Afficher le mot de passe');
          b.title = b.getAttribute('aria-label');
          champ.focus();
        });
        champ.form.addEventListener('submit', () => { champ.type = 'password'; }); // jamais mémorisé en clair par le navigateur
      })();
      </script>
    </div>
    <div class="boutons"><button class="btn noir" type="submit">Continuer</button></div>
  </form>

<?php elseif (!empty($erreurBase)): ?>
  <div class="flash err">La base de données est inaccessible. Vérifiez les réglages « db » dans config.php.</div>

<?php elseif ($page === 'registre' || $page === 'registre_fiche'): require __DIR__ . '/registre-vue.php'; ?>

<?php elseif ($page === 'publicite'): $vp = $valeursPub; ?>
  <div class="tete">
    <div><h1>Publicité</h1>
    <p>L'affiche visible dans la barre du menu du site : une photo, une vidéo, un texte et un lien, ensemble ou séparément.</p></div>
    <?php if ($pub): ?><span class="badge <?= $pub['actif'] ? 'sec' : '' ?>"><?= $pub['actif'] ? 'Affichée sur le site' : 'Masquée' ?></span><?php endif; ?>
  </div>
  <?php if ($erreurForm): ?><div class="flash err" role="alert"><?= h($erreurForm) ?></div><?php endif; ?>
  <form class="carte" method="post" enctype="multipart/form-data" id="form-pub">
    <input type="hidden" name="jeton" value="<?= $j ?>">
    <input type="hidden" name="action" value="pub_enregistrer">
    <p class="aide" style="margin:0 0 18px">Tout peut aller ensemble : une photo, une vidéo, un titre, un texte et un lien. Chaque partie est facultative.</p>
    <div class="grille">
      <div class="champ"><label for="fichier">Photo <span class="aide">(facultatif)</span></label>
        <?php if ($vp['fichier'] !== ''): ?>
          <div class="pub-actuel"><img src="../<?= h($vp['fichier']) ?>" alt="Photo actuelle de la publicité">
            <label class="case"><input type="checkbox" name="retirer_photo" value="1"> Retirer cette photo</label></div>
        <?php endif; ?>
        <input type="file" id="fichier" name="fichier" accept="image/jpeg,image/png,image/webp">
        <div class="aide">JPEG, PNG ou WebP, 20 Mo au maximum.<?= $vp['fichier'] !== '' ? ' Un nouveau fichier remplace la photo actuelle.' : '' ?></div>
        <img id="apercu-pub" alt="" hidden></div>
      <div class="champ"><label for="pub-video">Vidéo <span class="aide">(facultatif)</span></label>
        <?php if ($vp['video'] !== ''): ?>
          <div class="pub-actuel"><video src="../<?= h($vp['video']) ?>" controls muted playsinline preload="metadata"></video>
            <label class="case"><input type="checkbox" name="retirer_video" value="1"> Retirer cette vidéo</label></div>
        <?php endif; ?>
        <input type="file" id="pub-video" name="video" accept="video/mp4,video/webm,video/quicktime,.mov">
        <div class="aide">MP4, WebM ou MOV, 100 Mo au maximum. Elle se lance sans le son ; le visiteur peut activer le son.</div>
        <video id="apercu-video" controls muted playsinline hidden></video></div>
    </div>
    <div class="champ"><label for="pub-titre">Titre <span class="aide">(facultatif)</span></label>
      <input type="text" id="pub-titre" name="titre" maxlength="120" placeholder="ex. Exposition à Paris du 10 au 20 janvier" value="<?= h($vp['titre']) ?>"></div>
    <div class="champ"><label for="pub-texte">Texte <span class="aide">(facultatif)</span></label>
      <textarea id="pub-texte" name="texte" maxlength="1000" placeholder="ex. Venez découvrir les nouvelles toiles. Entrée libre."><?= h($vp['texte']) ?></textarea></div>
    <div class="champ"><label for="pub-lien">Lien <span class="aide">(facultatif : une adresse web que le visiteur peut ouvrir)</span></label>
      <input type="text" id="pub-lien" name="lien" maxlength="500" inputmode="url" placeholder="ex. https://www.exemple.com/exposition" value="<?= h($vp['lien']) ?>"></div>
    <label class="case"><input type="checkbox" name="actif" value="1" <?= $vp['actif'] ? 'checked' : '' ?>> Afficher sur le site</label>
    <div class="boutons">
      <button class="btn noir" type="submit">Enregistrer la publicité</button>
      <a class="btn" href="../#accueil" target="_blank" rel="noopener">Voir sur le site ↗</a>
    </div>
  </form>
  <?php if ($pub): ?>
  <form method="post" class="pub-supprimer" onsubmit="return confirm('Supprimer la publicité du site ? Sa photo ou sa vidéo sera effacée.')">
    <input type="hidden" name="jeton" value="<?= $j ?>">
    <button class="btn petit danger" name="action" value="pub_supprimer">Supprimer la publicité</button>
  </form>
  <?php endif; ?>

  <div class="tete" id="photos-affiche" style="margin-top:40px">
    <div><h2>Photos de l'affiche</h2>
    <p>Plusieurs éléments, chacun avec sa photo, sa vidéo, son texte et son lien (tout est facultatif). Sur le site, ils défilent dans la barre du menu ; un clic les agrandit avec leur description.</p></div>
    <span class="badge"><?= count($photosAffiche) ?> / <?= AFFICHE_MAX ?></span>
  </div>
  <form class="carte" method="post" enctype="multipart/form-data" id="form-affiche">
    <input type="hidden" name="jeton" value="<?= $j ?>">
    <input type="hidden" name="action" value="affiche_ajouter">
    <div class="grille">
      <div class="champ"><label for="affiche-fichier">Photo <span class="aide">(facultatif)</span></label>
        <input type="file" id="affiche-fichier" name="fichier" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime">
        <div class="aide">JPEG, PNG ou WebP, 20 Mo au maximum.</div>
        <img id="affiche-apercu" class="univers-apercu" alt="" hidden></div>
      <div class="champ"><label for="affiche-video">Vidéo <span class="aide">(facultatif)</span></label>
        <input type="file" id="affiche-video" name="video" accept="video/mp4,video/webm,video/quicktime,.mov">
        <div class="aide">MP4, WebM ou MOV, 100 Mo au maximum.</div>
        <video id="affiche-apercu-video" class="univers-apercu" muted playsinline hidden></video></div>
    </div>
    <div class="champ"><label for="affiche-titre">Titre <span class="aide">(facultatif)</span></label>
      <input type="text" id="affiche-titre" name="titre" maxlength="120" placeholder="ex. Vernissage à Paris"></div>
    <div class="champ"><label for="affiche-description">Description <span class="aide">(affichée quand on clique dessus)</span></label>
      <textarea id="affiche-description" name="description" maxlength="2000" placeholder="ex. Les nouvelles toiles présentées au public le 10 janvier. Entrée libre."></textarea></div>
    <div class="champ"><label for="affiche-lien">Lien <span class="aide">(facultatif : une adresse web que le visiteur peut ouvrir)</span></label>
      <input type="text" id="affiche-lien" name="lien" maxlength="500" inputmode="url" placeholder="ex. https://www.exemple.com/vernissage"></div>
    <div class="boutons"><button class="btn noir" type="submit"<?= count($photosAffiche) >= AFFICHE_MAX ? ' disabled' : '' ?>>Ajouter à l'affiche</button><a class="btn" href="../#pub" target="_blank" rel="noopener">Voir sur le site ↗</a></div>
  </form>
  <div class="liste affiche-liste" style="margin-top:24px">
    <?php if (!$photosAffiche): ?><p class="vide">Rien sur l'affiche pour l'instant.</p><?php endif; ?>
    <?php foreach ($photosAffiche as $k => $m): $mid = (int)$m['id']; ?>
      <div class="ligne affiche-ligne" id="affiche-<?= $mid ?>">
        <span class="affiche-medias"><?php if ($m['fichier'] !== ''): ?><img src="../<?= h($m['fichier']) ?>" alt=""><?php endif; ?><?php if ($m['video'] !== ''): ?><video src="../<?= h($m['video']) ?>" muted playsinline preload="metadata"></video><?php endif; ?><?php if ($m['fichier'] === '' && $m['video'] === ''): ?><span class="affiche-seul-texte">Texte</span><?php endif; ?></span>
        <form method="post" class="affiche-texte">
          <input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $mid ?>">
          <label class="sr" for="affiche-titre-<?= $mid ?>">Titre</label>
          <input type="text" id="affiche-titre-<?= $mid ?>" name="titre" maxlength="120" value="<?= h($m['titre']) ?>" placeholder="Titre (facultatif)">
          <label class="sr" for="affiche-description-<?= $mid ?>">Description</label>
          <textarea id="affiche-description-<?= $mid ?>" name="description" maxlength="2000" rows="3" placeholder="Description"><?= h($m['description']) ?></textarea>
          <label class="sr" for="affiche-lien-<?= $mid ?>">Lien</label>
          <input type="text" id="affiche-lien-<?= $mid ?>" name="lien" maxlength="500" inputmode="url" value="<?= h($m['lien']) ?>" placeholder="Lien (facultatif) : https://…">
          <button class="btn petit" name="action" value="affiche_modifier">Enregistrer le texte</button>
        </form>
        <div class="actions">
          <form method="post"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $mid ?>"><button class="btn petit" name="action" value="affiche_monter" aria-label="Monter" <?= $k === 0 ? 'disabled' : '' ?>>↑</button></form>
          <form method="post"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $mid ?>"><button class="btn petit" name="action" value="affiche_descendre" aria-label="Descendre" <?= $k === count($photosAffiche) - 1 ? 'disabled' : '' ?>>↓</button></form>
          <form method="post" onsubmit="return confirm('Retirer cet élément de l\'affiche ? Il sera effacé.')"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $mid ?>"><button class="btn petit danger" name="action" value="affiche_supprimer">Supprimer</button></form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <script>
  (() => {
    const ap = document.getElementById('affiche-apercu'), av = document.getElementById('affiche-apercu-video');
    for (const f of [document.getElementById('affiche-fichier'), document.getElementById('affiche-video')]) {
      let url = null, el = null;
      f.addEventListener('change', () => {
        if (el) el.hidden = true;
        const x = f.files[0]; if (!x) return;
        const video = x.type.startsWith('video/'), max = video ? 100 : 20;
        if (x.size > max * 1024 * 1024) { alert((video ? 'Cette vidéo' : 'Cette photo') + ' dépasse ' + max + ' Mo.'); f.value = ''; return; }
        if (url) URL.revokeObjectURL(url);
        url = URL.createObjectURL(x); el = video ? av : ap; el.src = url; el.hidden = false;
      });
    }
    document.getElementById('form-affiche').addEventListener('submit', e => { const b = e.target.querySelector('button[type=submit]'); b.disabled = true; b.textContent = 'Envoi en cours…'; });
  })();
  </script>
  <script>
  (() => {
    // Aperçu de la photo et de la vidéo avant l'envoi (les deux peuvent être choisies ensemble).
    const f = document.getElementById('form-pub');
    const apercu = (champ, el, max, nom) => {
      let url = null;
      champ.addEventListener('change', () => {
        el.hidden = true;
        const x = champ.files[0]; if (!x) return;
        if (x.size > max * 1024 * 1024) { alert(`${nom} dépasse ${max} Mo.`); champ.value = ''; return; }
        if (url) URL.revokeObjectURL(url);
        url = URL.createObjectURL(x); el.src = url; el.hidden = false;
      });
    };
    apercu(document.getElementById('fichier'), document.getElementById('apercu-pub'), 20, 'Cette photo');
    apercu(document.getElementById('pub-video'), document.getElementById('apercu-video'), 100, 'Cette vidéo');
    f.addEventListener('submit', () => { const b = f.querySelector('button[type=submit]'); b.disabled = true; b.textContent = [...f.querySelectorAll('input[type=file]')].some(i => i.files.length) ? 'Envoi du fichier…' : 'Enregistrement…'; });
  })();
  </script>

<?php elseif ($page === 'univers'): ?>
  <div class="tete">
    <div><h1>L'univers de l'artiste</h1>
    <p>Photos et vidéos affichées en miniatures sur l'accueil du site, à gauche du tableau. Un clic les agrandit. Le portrait de Lima Bamba est toujours en premier.</p></div>
    <span class="badge"><?= count($univers) ?> / <?= UNIVERS_MAX ?></span>
  </div>
  <form class="carte" method="post" enctype="multipart/form-data" id="form-univers">
    <input type="hidden" name="jeton" value="<?= $j ?>">
    <input type="hidden" name="action" value="univers_ajouter">
    <div class="grille">
      <div class="champ"><label for="univers-fichier">Photo ou vidéo</label>
        <input type="file" id="univers-fichier" name="fichier" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime,.mov" required>
        <div class="aide">Photo JPEG, PNG ou WebP (20 Mo au maximum) ou vidéo MP4, WebM ou MOV (100 Mo au maximum).</div>
        <img id="univers-apercu-photo" class="univers-apercu" alt="" hidden><video id="univers-apercu-video" class="univers-apercu" controls muted playsinline hidden></video></div>
      <div class="champ"><label for="univers-titre">Légende <span class="aide">(facultatif)</span></label>
        <input type="text" id="univers-titre" name="titre" maxlength="120" placeholder="ex. À l'atelier, été 2026"></div>
    </div>
    <div class="boutons"><button class="btn noir" type="submit"<?= count($univers) >= UNIVERS_MAX ? ' disabled' : '' ?>>Ajouter à l'univers</button><a class="btn" href="../#accueil" target="_blank" rel="noopener">Voir sur le site ↗</a></div>
  </form>
  <div class="liste univers-liste" style="margin-top:24px">
    <?php if (!$univers): ?><p class="vide">Aucune photo ni vidéo pour l'instant : seul le portrait de l'artiste est affiché.</p><?php endif; ?>
    <?php foreach ($univers as $k => $m): $mid = (int)$m['id']; ?>
      <div class="ligne" id="univers-<?= $mid ?>">
        <?php if ($m['type'] === 'video'): ?><video src="../<?= h($m['fichier']) ?>#t=0.5" muted playsinline preload="metadata"></video><?php else: ?><img src="../<?= h($m['fichier']) ?>" alt=""><?php endif; ?>
        <div><h2><?= h($m['titre'] !== '' ? $m['titre'] : ($m['type'] === 'video' ? 'Vidéo' : 'Photo')) ?></h2>
          <div class="meta"><?= $m['type'] === 'video' ? 'Vidéo' : 'Photo' ?> · ajoutée le <?= h(date('d/m/Y', strtotime($m['cree_le']))) ?></div></div>
        <div class="actions">
          <form method="post"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $mid ?>"><button class="btn petit" name="action" value="univers_monter" aria-label="Monter" <?= $k === 0 ? 'disabled' : '' ?>>↑</button></form>
          <form method="post"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $mid ?>"><button class="btn petit" name="action" value="univers_descendre" aria-label="Descendre" <?= $k === count($univers) - 1 ? 'disabled' : '' ?>>↓</button></form>
          <form method="post" onsubmit="return confirm('Retirer ce fichier du site ? Il sera effacé.')"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $mid ?>"><button class="btn petit danger" name="action" value="univers_supprimer">Supprimer</button></form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <script>
  (() => {
    const f = document.getElementById('univers-fichier'), ph = document.getElementById('univers-apercu-photo'), vi = document.getElementById('univers-apercu-video');
    let url = null;
    f.addEventListener('change', () => {
      ph.hidden = vi.hidden = true;
      const x = f.files[0]; if (!x) return;
      const video = x.type.startsWith('video/') || /\.mov$/i.test(x.name), max = video ? 100 : 20;
      if (x.size > max * 1024 * 1024) { alert(`Ce fichier dépasse ${max} Mo.`); f.value = ''; return; }
      if (url) URL.revokeObjectURL(url);
      url = URL.createObjectURL(x);
      if (video) { vi.src = url; vi.hidden = false; } else { ph.src = url; ph.hidden = false; }
    });
    document.getElementById('form-univers').addEventListener('submit', e => { const b = e.target.querySelector('button[type=submit]'); b.disabled = true; b.textContent = 'Envoi du fichier…'; });
  })();
  </script>

<?php elseif ($page === 'messages'): ?>
  <div class="tete">
    <div><h1>Messages</h1>
    <p><?= count($messages) ?> message<?= count($messages) > 1 ? 's' : '' ?> reçu<?= count($messages) > 1 ? 's' : '' ?> par le formulaire du site<?= $nbNouveaux ? ', dont ' . $nbNouveaux . ' nouveau' . ($nbNouveaux > 1 ? 'x' : '') : '' ?>. Les nouveaux sont en haut.</p></div>
  </div>
  <?php if (!$messages): ?>
    <div class="liste"><div class="vide">Aucun message pour l'instant. Les demandes envoyées depuis le formulaire « Contact » du site apparaîtront ici.</div></div>
  <?php endif; ?>
  <?php foreach ($messages as $m): $mid = (int)$m['id']; $telLien = preg_replace('/[^\d+]/', '', (string)$m['telephone']); ?>
    <article class="message<?= $m['traitee'] ? ' traite' : '' ?>" id="message-<?= $mid ?>">
      <div class="message-tete">
        <h2><?= h($m['nom']) ?><?php if (!$m['traitee']): ?> <span class="badge nouveau">Nouveau</span><?php else: ?> <span class="badge">Traité</span><?php endif; ?></h2>
        <time datetime="<?= h(date('c', strtotime($m['recue_le']))) ?>">Reçu le <?= h(date('d/m/Y à H:i', strtotime($m['recue_le']))) ?></time>
      </div>
      <dl class="coord">
        <div><dt>E-mail</dt><dd><a href="mailto:<?= h($m['email']) ?>"><?= h($m['email']) ?></a></dd></div>
        <div><dt>Téléphone</dt><dd><?= $m['telephone'] !== '' ? '<a href="tel:' . h($telLien) . '">' . h($m['telephone']) . '</a>' : '<span class="aide">non indiqué</span>' ?></dd></div>
        <div><dt>Concerne</dt><dd><?= h(match ($m['oeuvre']) { 'Commande' => 'Commande d\'une œuvre sur mesure', 'Simple message' => 'Simple message', 'Non précisée', '' => 'Non précisé', default => 'Achat du tableau « ' . $m['oeuvre'] . ' »' }) ?></dd></div>
      </dl>
      <div class="message-texte"><?= $m['message'] !== '' ? h($m['message']) : '<span class="aide">(pas de message, seulement les coordonnées)</span>' ?></div>
      <div class="actions message-actions">
        <a class="btn petit noir" href="mailto:<?= h($m['email']) ?>?subject=<?= rawurlencode('LIMART : votre message' . ($m['oeuvre'] !== '' ? ' (' . $m['oeuvre'] . ')' : '')) ?>">Répondre par e-mail</a>
        <?php if ($telLien !== ''): ?><a class="btn petit" href="tel:<?= h($telLien) ?>">Appeler</a><?php endif; ?>
        <form method="post"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $mid ?>">
          <button class="btn petit" name="action" value="message_traite"><?= $m['traitee'] ? 'Remettre en nouveau' : 'Marquer comme traité' ?></button>
        </form>
        <form method="post" onsubmit="return confirm('Supprimer définitivement le message de <?= h(addslashes($m['nom'])) ?> ?')"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $mid ?>">
          <button class="btn petit danger" name="action" value="message_supprimer">Supprimer</button>
        </form>
      </div>
    </article>
  <?php endforeach; ?>

<?php elseif ($page === 'formulaire'): $v = $valeurs; ?>
  <div class="tete">
    <div><h1><?= $v['id'] ? 'Modifier « ' . h($v['titre']) . ' »' : 'Ajouter une œuvre' ?></h1>
    <p>Les champs laissés vides n'apparaissent pas sur le site.</p></div>
    <a href="./">← Retour à la liste</a>
  </div>
  <?php if ($erreurForm): ?><div class="flash err" role="alert"><?= h($erreurForm) ?></div><?php endif; ?>
  <form class="carte" method="post" enctype="multipart/form-data" id="form-oeuvre">
    <input type="hidden" name="jeton" value="<?= $j ?>">
    <input type="hidden" name="action" value="enregistrer">
    <input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
    <div class="grille">
      <div class="full">
        <label for="photo">Photo de l'œuvre<?= $v['id'] ? ' (laisser vide pour garder la photo actuelle)' : '' ?></label>
        <div class="photo" id="zone-photo">
          <?php if (!empty($v['image'])): ?><img src="../<?= h($v['image']) ?>" alt="Photo actuelle" id="apercu"><?php else: ?><img alt="" id="apercu" hidden><?php endif; ?>
          <div>
            <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" <?= $v['id'] ? '' : 'required' ?>>
            <div class="aide">Glissez-déposez une photo ici ou choisissez un fichier (JPEG, PNG ou WebP, 20 Mo max.). Redressée et optimisée automatiquement.</div>
          </div>
        </div>
      </div>
      <div class="full"><label for="titre">Titre *</label><input type="text" id="titre" name="titre" maxlength="120" required value="<?= h($v['titre']) ?>"></div>
      <div><label for="dimensions">Dimensions</label><input type="text" id="dimensions" name="dimensions" maxlength="60" placeholder="40 × 50 cm" value="<?= h($v['dimensions']) ?>"></div>
      <div><label for="creation">Création</label><input type="text" id="creation" name="creation" maxlength="80" placeholder="6 mois de peinture" value="<?= h($v['creation']) ?>"></div>
      <div><label for="technique">Technique</label><input type="text" id="technique" name="technique" maxlength="80" value="<?= h($v['technique']) ?>"></div>
      <div><label for="prix">Prix (affiché sur le site)</label><input type="text" id="prix" name="prix" maxlength="40" placeholder="ex. 201 000 €" value="<?= h($v['prix']) ?>">
        <div class="aide">Écrivez le prix avec le symbole €, ex. 201 000 €. Laissé vide : aucun prix n'est affiché.</div></div>
      <div class="full"><label for="texte">Texte de présentation</label><textarea id="texte" name="texte" maxlength="5000"><?= h($v['texte']) ?></textarea></div>
      <div class="full"><label for="description_image">Description de l'image (facultatif)</label><input type="text" id="description_image" name="description_image" maxlength="255" placeholder="ex. figure bleue sur fond jaune" value="<?= h($v['description_image']) ?>">
        <div class="aide">Lue par les personnes malvoyantes et par Google. Quelques mots sur ce qu'on voit.</div></div>
      <div><label for="vente">Statut de vente</label><select id="vente" name="vente">
          <option value="en_vente" <?= ($v['vente'] ?? 'en_vente') !== 'vendu' ? 'selected' : '' ?>>En vente</option>
          <option value="vendu" <?= ($v['vente'] ?? '') === 'vendu' ? 'selected' : '' ?>>Vendu</option>
        </select>
        <div class="aide">« Vendu » : la mention s'affiche sur le site et le bouton d'achat est remplacé par « Commander une œuvre sur mesure ».</div></div>
      <div class="full"><label class="case"><input type="checkbox" name="visible" value="1" <?= $v['visible'] ? 'checked' : '' ?>> Visible sur le site</label></div>
    </div>
    <div class="boutons">
      <button class="btn noir" type="submit"><?= $v['id'] ? 'Enregistrer les modifications' : 'Ajouter à la collection' ?></button>
      <a class="btn" href="./">Annuler</a>
    </div>
  </form>
  <script>
  const f=document.getElementById('photo'),ap=document.getElementById('apercu'),zone=document.getElementById('zone-photo');
  let urlApercu=null;
  function montrer(x){if(!x)return;if(x.size>20*1024*1024){alert('Cette photo dépasse 20 Mo.');f.value='';return}if(urlApercu)URL.revokeObjectURL(urlApercu);urlApercu=URL.createObjectURL(x);ap.src=urlApercu;ap.hidden=false}
  f.addEventListener('change',()=>montrer(f.files[0]));
  ['dragenter','dragover'].forEach(ev=>zone.addEventListener(ev,e=>{e.preventDefault();zone.classList.add('survol')}));
  ['dragleave','drop'].forEach(ev=>zone.addEventListener(ev,e=>{e.preventDefault();zone.classList.remove('survol')}));
  zone.addEventListener('drop',e=>{const x=e.dataTransfer?.files?.[0];if(!x)return;const dt=new DataTransfer();dt.items.add(x);f.files=dt.files;montrer(x)});
  document.getElementById('form-oeuvre').addEventListener('submit',e=>{const b=e.target.querySelector('button[type=submit]');b.disabled=true;b.textContent='Enregistrement…'});
  </script>

<?php else: $nbVisibles = count(array_filter($oeuvres, fn($o) => $o['visible'])); ?>
  <?php if ($aCompleter): ?><a class="flash alerte-messages" href="?page=registre_fiche&amp;id=<?= $aCompleter ?>">Registre LIMART : <strong>compléter la fiche de la nouvelle œuvre</strong> (dates de réalisation, matériaux) puis la valider pour lui attribuer son matricule →</a><?php endif; ?>
  <?php if ($nbNouveaux): ?><a class="flash alerte-messages" href="?page=messages">Vous avez <strong><?= $nbNouveaux ?> nouveau<?= $nbNouveaux > 1 ? 'x' : '' ?> message<?= $nbNouveaux > 1 ? 's' : '' ?></strong> envoyé<?= $nbNouveaux > 1 ? 's' : '' ?> depuis le site. Voir les messages →</a><?php endif; ?>
  <div class="tete">
    <div><h1>La collection</h1>
    <p><?= count($oeuvres) ?> œuvre<?= count($oeuvres) > 1 ? 's' : '' ?>, dont <?= $nbVisibles ?> visible<?= $nbVisibles > 1 ? 's' : '' ?> sur le site. L'ordre ici est celui du site.</p></div>
    <a class="btn noir" href="?page=formulaire">+ Ajouter une œuvre</a>
  </div>
  <div class="liste">
  <?php if (!$oeuvres): ?><div class="vide">Aucune œuvre. Cliquez sur « Ajouter une œuvre ».</div><?php endif; ?>
  <?php foreach ($oeuvres as $k => $o): $oid = (int)$o['id']; ?>
    <div class="ligne<?= $o['visible'] ? '' : ' masquee' ?>">
      <img src="../<?= h($o['image']) ?>" alt="" loading="lazy">
      <div>
        <h2><?= h($o['titre']) ?><?php if ($o['vente'] === 'vendu'): ?><span class="badge vendu">Vendu</span><?php else: ?><span class="badge en-vente">En vente</span><?php endif; ?><?php if (!$o['visible']): ?><span class="badge">Masquée</span><?php endif; ?></h2>
        <div class="meta"><?= h(implode(' · ', array_filter([$o['prix'], $o['dimensions'], $o['creation']]))) ?></div>
        <div class="meta"><?php $fc = $fichesCatalogue[$oid] ?? null; ?><?php if ($fc && $fc['matricule']): ?><a href="?page=registre_fiche&amp;id=<?= (int)$fc['id'] ?>" class="matricule-liste">N° <?= h($fc['matricule']) ?></a><?php else: ?><a href="?page=registre<?= $fc ? '_fiche&amp;id=' . (int)$fc['id'] : '' ?>" class="matricule-liste a-faire">Registre : à valider</a><?php endif; ?></div>
      </div>
      <div class="actions">
        <form method="post"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $oid ?>">
          <button class="btn petit" name="action" value="monter" title="Monter" aria-label="Monter « <?= h($o['titre']) ?> »" <?= $k === 0 ? 'disabled' : '' ?>>↑</button>
          <button class="btn petit" name="action" value="descendre" title="Descendre" aria-label="Descendre « <?= h($o['titre']) ?> »" <?= $k === count($oeuvres) - 1 ? 'disabled' : '' ?>>↓</button>
        </form>
        <a class="btn petit" href="?page=formulaire&amp;id=<?= $oid ?>">Modifier</a>
        <form method="post"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $oid ?>">
          <button class="btn petit" name="action" value="visible"><?= $o['visible'] ? 'Masquer' : 'Afficher' ?></button>
        </form>
        <form method="post"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $oid ?>">
          <button class="btn petit" name="action" value="vente"><?= $o['vente'] === 'vendu' ? 'Remettre en vente' : 'Marquer vendu' ?></button>
        </form>
        <form method="post" onsubmit="return confirm('Retirer définitivement « <?= h(addslashes($o['titre'])) ?> » du site ? La photo sera supprimée.')"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="id" value="<?= $oid ?>">
          <button class="btn petit danger" name="action" value="supprimer">Supprimer</button>
        </form>
      </div>
    </div>
  <?php endforeach; ?>
  </div>

  <?php if ($journal): ?>
  <details class="journal">
    <summary>Activité de sécurité récente (<?= count($journal) ?> derniers événements)</summary>
    <table>
      <?php foreach ($journal as $ev): ?>
      <tr>
        <td class="date"><?= h(date('d/m/Y H:i', strtotime($ev['quand']))) ?></td>
        <td><strong><?= h($ev['evenement']) ?></strong></td>
        <td><?= h($ev['detail']) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </details>
  <?php endif; ?>
<?php endif; ?>
</div></main>
</body>
</html>

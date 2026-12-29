<?php
/* LIMART : photos et vidéos « L'univers de l'artiste » (miniatures de l'accueil), lues par la page du site. */
declare(strict_types=1);
require __DIR__ . '/noyau/commun.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');

try {
    $l = db()->query('SELECT type, fichier, titre, largeur, hauteur FROM univers ORDER BY ordre, id LIMIT ' . UNIVERS_MAX)->fetchAll();
    echo json_encode(array_map(fn($m) => [
        'type' => $m['type'] === 'video' ? 'video' : 'photo',
        'src' => $m['fichier'],
        'titre' => $m['titre'],
        'w' => (int)$m['largeur'],
        'h' => (int)$m['hauteur'],
    ], $l), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('[LIMART] univers.php : ' . $e->getMessage());
    http_response_code(503);
    echo '[]';
}

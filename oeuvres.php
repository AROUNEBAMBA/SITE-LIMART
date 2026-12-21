<?php
/* LIMART : liste publique des œuvres visibles, lue par la page du site. */
declare(strict_types=1);
require __DIR__ . '/noyau/commun.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');

try {
    // Matricule officiel affiché seulement pour les œuvres validées au registre (ni brouillon, ni révoquée).
    $lignes = db()->query("SELECT o.slug, o.titre, o.dimensions, o.creation, o.technique, o.prix, o.texte, o.description_image, o.image, o.largeur, o.hauteur, o.vente,
                                  IF(r.statut IN ('enregistree', 'signalee'), r.matricule, NULL) AS matricule
                           FROM oeuvres o LEFT JOIN registre_oeuvres r ON r.oeuvre_id = o.id
                           WHERE o.visible = 1 ORDER BY o.ordre, o.id")->fetchAll();
    echo json_encode(array_map(fn($o) => [
        'id' => $o['slug'],
        't' => $o['titre'],
        'd' => $o['dimensions'],
        'time' => $o['creation'],
        'tech' => $o['technique'],
        'p' => $o['prix'],
        'x' => $o['texte'],
        'a' => $o['description_image'],
        'img' => $o['image'],
        'w' => (int)$o['largeur'],
        'h' => (int)$o['hauteur'],
        'mat' => $o['matricule'],
        'v' => $o['vente'] === 'vendu' ? 'vendu' : 'en_vente',
    ], $lignes), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('[LIMART] oeuvres.php : ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['erreur' => 'indisponible']);
}

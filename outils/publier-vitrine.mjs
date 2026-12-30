// Publie la vitrine du site sur GitHub Pages (branche « gh-pages » du dépôt GitHub).
// Seules les pages publiques partent : index.html et les photos des œuvres. Jamais le PHP, la configuration ni les outils.
// Lien du site : https://<compte>.github.io/<dépôt>/
// Utilisation : npm run publier-vitrine
import { execFileSync } from "node:child_process";
import { mkdtempSync, mkdirSync, copyFileSync, cpSync, readdirSync, writeFileSync, rmSync } from "node:fs";
import { join, dirname } from "node:path";
import { tmpdir } from "node:os";
import { fileURLToPath } from "node:url";

const RACINE = join(dirname(fileURLToPath(import.meta.url)), "..");
const git = (args, cwd) => execFileSync("git", args, { cwd, encoding: "utf8", stdio: ["ignore", "pipe", "inherit"] }).trim();

const depot = git(["remote", "get-url", "origin"], RACINE);
const m = depot.match(/github\.com[/:]([^/]+)\/(.+?)(\.git)?$/);
if (!m) throw new Error("Le dépôt « origin » n'est pas sur GitHub : " + depot);

function pageInfo(racine, titre, texte) {
  return `<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>${titre} · LIMART</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;1,400&family=Inter:wght@300;400;500&display=swap" rel="stylesheet">
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#fff;color:#0a0a0a;font:300 16px/1.7 Inter,Arial,sans-serif;padding:24px;box-sizing:border-box}
main{max-width:560px;text-align:center}
.logo{font:400 15px Inter,sans-serif;letter-spacing:.5em;text-decoration:none;color:#0a0a0a}
h1{font:400 clamp(40px,8vw,64px)/1.05 "Cormorant Garamond",Georgia,serif;margin:28px 0 18px}
p{color:#555;margin:0 0 14px}
.contact a{color:#0a0a0a}
.btn{display:inline-block;margin-top:22px;padding:14px 30px;border:1px solid #0a0a0a;color:#0a0a0a;text-decoration:none;font-size:14px;letter-spacing:.04em}
.btn:hover{background:#0a0a0a;color:#fff}
</style>
</head>
<body>
<main>
  <a class="logo" href="${racine}">LIMART</a>
  <h1>${titre}</h1>
  <p>${texte}</p>
  <p class="contact"><a href="mailto:contactlimart@gmail.com">contactlimart@gmail.com</a> · <a href="tel:+33617860212">06 17 86 02 12</a></p>
  <a class="btn" href="${racine}">Revenir à la collection</a>
</main>
</body>
</html>
`;
}

const dossier = mkdtempSync(join(tmpdir(), "limart-vitrine-"));
try {
  copyFileSync(join(RACINE, "index.html"), join(dossier, "index.html"));
  // La salle d'exposition 3D (bibliothèque libre Three.js, licence MIT).
  cpSync(join(RACINE, "js"), join(dossier, "js"), { recursive: true });
  mkdirSync(join(dossier, "img"));
  // Seulement les photos du dossier img/ (pas les sous-dossiers : envois de l'espace artiste, registre).
  for (const f of readdirSync(join(RACINE, "img"), { withFileTypes: true })) {
    if (f.isFile() && /\.(jpe?g|png|webp)$/i.test(f.name)) copyFileSync(join(RACINE, "img", f.name), join(dossier, "img", f.name));
  }
  // Les liens « Espace artiste » et « Vérifier une œuvre » du bas de page mènent à une page d'explication :
  // ces services ont besoin de PHP et d'une base de données (hébergement complet, Hostinger).
  mkdirSync(join(dossier, "admin"));
  writeFileSync(join(dossier, "admin", "index.html"), pageInfo("../", "Espace artiste",
    "L'espace artiste (connexion, ajout et modification des œuvres, messages, publicité, registre et certificats) fonctionne sur l'hébergement complet du site. Cette adresse GitHub est la vitrine publique : elle montre la collection mais ne peut pas enregistrer de données."));
  writeFileSync(join(dossier, "verifier.html"), pageInfo("./", "Vérifier une œuvre",
    "La vérification d'un matricule ou d'un certificat d'authenticité LIMART se fait sur le site officiel complet. Pour toute vérification dès maintenant, contactez la galerie."));
  writeFileSync(join(dossier, ".nojekyll"), ""); // fichiers servis tels quels
  writeFileSync(join(dossier, "robots.txt"), "User-agent: *\nAllow: /\n");

  git(["init", "-q", "-b", "gh-pages"], dossier);
  git(["add", "-A"], dossier);
  git(["commit", "-q", "-m", "Vitrine LIMART (pages publiques du site)"], dossier);
  // La branche gh-pages ne contient que la vitrine fabriquée ici : elle est remplacée à chaque publication.
  git(["push", "-q", "--force", depot, "gh-pages"], dossier);
  console.log(`Vitrine publiée. Lien du site (actif après une ou deux minutes) :\nhttps://${m[1].toLowerCase()}.github.io/${m[2]}/`);
} finally {
  rmSync(dossier, { recursive: true, force: true });
}

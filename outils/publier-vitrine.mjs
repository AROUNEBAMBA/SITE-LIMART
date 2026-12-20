// Publie la vitrine du site sur GitHub Pages (branche « gh-pages » du dépôt GitHub).
// Seules les pages publiques partent : index.html et les photos des œuvres. Jamais le PHP, la configuration ni les outils.
// Lien du site : https://<compte>.github.io/<dépôt>/
// Utilisation : npm run publier-vitrine
import { execFileSync } from "node:child_process";
import { mkdtempSync, mkdirSync, copyFileSync, readdirSync, writeFileSync, rmSync } from "node:fs";
import { join, dirname } from "node:path";
import { tmpdir } from "node:os";
import { fileURLToPath } from "node:url";

const RACINE = join(dirname(fileURLToPath(import.meta.url)), "..");
const git = (args, cwd) => execFileSync("git", args, { cwd, encoding: "utf8", stdio: ["ignore", "pipe", "inherit"] }).trim();

const depot = git(["remote", "get-url", "origin"], RACINE);
const m = depot.match(/github\.com[/:]([^/]+)\/(.+?)(\.git)?$/);
if (!m) throw new Error("Le dépôt « origin » n'est pas sur GitHub : " + depot);

const dossier = mkdtempSync(join(tmpdir(), "limart-vitrine-"));
try {
  copyFileSync(join(RACINE, "index.html"), join(dossier, "index.html"));
  mkdirSync(join(dossier, "img"));
  // Seulement les photos du dossier img/ (pas les sous-dossiers : envois de l'espace artiste, registre).
  for (const f of readdirSync(join(RACINE, "img"), { withFileTypes: true })) {
    if (f.isFile() && /\.(jpe?g|png|webp)$/i.test(f.name)) copyFileSync(join(RACINE, "img", f.name), join(dossier, "img", f.name));
  }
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

// Prépare le paquet à envoyer sur Hostinger : hostinger/limart-hostinger.zip
// Il contient le site complet et un config.php rempli pour Hostinger. Ce fichier reprend du config.php local
// le mot de passe de l'espace artiste, la clé de double authentification et les codes de secours, sans les changer.
//
// Utilisation (valeurs données par hPanel) :
//   npm run preparer-hostinger -- --domaine limart.art --db-nom u123_limart --db-utilisateur u123_limart --db-mdp "..."
//   options : --smtp-utilisateur contact@limart.art --smtp-mdp "..."  (boîte mail Hostinger, recommandé)
//
// Le dossier hostinger/ n'est jamais envoyé sur GitHub : il contient des mots de passe.
import { execFileSync } from "node:child_process";
import { cpSync, existsSync, mkdirSync, rmSync, writeFileSync, readdirSync, statSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const RACINE = join(dirname(fileURLToPath(import.meta.url)), "..");
const PHP = join(process.env.LOCALAPPDATA || "", "limart-outils", "php", "php.exe");
const SORTIE = join(RACINE, "hostinger");

const args = {};
for (let i = 2; i < process.argv.length; i++) {
  const a = process.argv[i];
  if (a.startsWith("--")) args[a.slice(2)] = process.argv[i + 1] ?? "", i++;
}
const manque = ["domaine", "db-nom", "db-utilisateur", "db-mdp"].filter((k) => !args[k]);
if (manque.length) {
  console.error("Il manque : " + manque.map((k) => "--" + k).join(", ") + "\nExemple : npm run preparer-hostinger -- --domaine limart.art --db-nom u123_limart --db-utilisateur u123_limart --db-mdp \"motdepasse\"");
  process.exit(1);
}
const domaine = args.domaine.replace(/^https?:\/\//, "").replace(/\/.*$/, "").toLowerCase();
if (!/^[a-z0-9-]+(\.[a-z0-9-]+)+$/.test(domaine)) throw new Error("Nom de domaine invalide : " + args.domaine);
if (!existsSync(join(RACINE, "config.php"))) throw new Error("config.php introuvable : lancez d'abord npm run activer-2fa");

// 1. Copie des fichiers du site (jamais : outils, tests, node_modules, fichiers de travail, envois locaux).
rmSync(SORTIE, { recursive: true, force: true });
const SITE = join(SORTIE, "public_html");
mkdirSync(SITE, { recursive: true });
for (const f of ["index.html", "contact.php", "oeuvres.php", "oeuvre.php", "publicite.php", "univers.php", "verifier.php", ".htaccess", "robots.txt", "sitemap.xml", "googlee015565640d2594c.html", "favicon.ico"]) cpSync(join(RACINE, f), join(SITE, f));
for (const d of ["admin", "noyau", "js"]) cpSync(join(RACINE, d), join(SITE, d), { recursive: true });
mkdirSync(join(SITE, "img"));
for (const f of readdirSync(join(RACINE, "img"))) {
  const chemin = join(RACINE, "img", f);
  if (statSync(chemin).isFile() && /\.(jpe?g|png|webp)$/i.test(f)) cpSync(chemin, join(SITE, "img", f));
}
for (const d of ["oeuvres", "pub", "registre", "univers"]) {
  mkdirSync(join(SITE, "img", d));
  cpSync(join(RACINE, "img", d, ".htaccess"), join(SITE, "img", d, ".htaccess"));
}
mkdirSync(join(SITE, "prive"));
cpSync(join(RACINE, "prive", ".htaccess"), join(SITE, "prive", ".htaccess"));

// 2. config.php pour Hostinger, écrit par PHP à partir du config.php local (rien n'est retapé à la main).
const script = `
$c = require $argv[1];
$c['db'] = ['hote' => 'localhost', 'port' => 3306, 'nom' => $argv[3], 'utilisateur' => $argv[4], 'mot_de_passe' => $argv[5]];
$c['smtp'] = $argv[6] !== ''
    ? ['hote' => 'smtp.hostinger.com', 'port' => 465, 'securite' => 'ssl', 'utilisateur' => $argv[6], 'mot_de_passe' => $argv[7]]
    : ['hote' => '', 'port' => 465, 'securite' => 'ssl', 'utilisateur' => '', 'mot_de_passe' => ''];
$c['url_site'] = 'https://' . $argv[8];
$entete = "<?php\\n// LIMART : réglages du site en ligne (Hostinger, " . $argv[8] . "). Fichier protégé, jamais sur GitHub.\\n";
file_put_contents($argv[2], $entete . 'return ' . var_export($c, true) . ";\\n");
$v = require $argv[2];
echo is_array($v) && $v['db']['nom'] === $argv[3] && !empty($v['admin_totp_secret']) ? 'ok' : 'erreur';
`;
const res = execFileSync(PHP, ["-r", script, join(RACINE, "config.php"), join(SITE, "config.php"), args["db-nom"], args["db-utilisateur"], args["db-mdp"],
  args["smtp-utilisateur"] || "", args["smtp-mdp"] || "", domaine], { encoding: "utf8" });
if (res.trim() !== "ok") throw new Error("config.php n'a pas pu être préparé : " + res);

// 3. Archive ZIP à décompresser dans public_html (hPanel > Gestionnaire de fichiers > Extraire).
const zip = join(SORTIE, "limart-hostinger.zip");
// Chemins avec « / » dans l'archive (Hostinger est sous Linux : « \\ » y créerait de faux noms de fichiers).
execFileSync("powershell", ["-NoProfile", "-Command", `
  Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
  $src = (Resolve-Path -LiteralPath '${SITE.replace(/'/g, "''")}').Path.TrimEnd('\\') + '\\'
  $z = [IO.Compression.ZipFile]::Open('${zip.replace(/'/g, "''")}', 'Create')
  Get-ChildItem -LiteralPath $src -Recurse -File -Force | ForEach-Object {
    $nom = $_.FullName.Substring($src.Length).Replace('\\', '/')
    [void][IO.Compression.ZipFileExtensions]::CreateEntryFromFile($z, $_.FullName, $nom, 'Optimal')
  }
  $z.Dispose()`]);
writeFileSync(join(SORTIE, "LISEZ-MOI.txt"),
  `Paquet LIMART pour Hostinger (${domaine})\r\n\r\n` +
  `1. hPanel > Sites web > ${domaine} > Gestionnaire de fichiers > dossier public_html\r\n` +
  `2. Supprimer le fichier default.php s'il existe\r\n` +
  `3. Envoyer limart-hostinger.zip, clic droit > Extraire (dans public_html)\r\n` +
  `4. Supprimer limart-hostinger.zip du serveur\r\n` +
  `5. Ouvrir https://${domaine} puis https://${domaine}/admin/\r\n\r\n` +
  `Ce dossier contient des mots de passe : ne le partagez pas et ne l'envoyez jamais par e-mail.\r\n`);
console.log(`Paquet prêt : ${zip}\nSite : https://${domaine}   Espace artiste : https://${domaine}/admin/`);

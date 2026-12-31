// Démarre sur l'ordinateur la même chose que chez Hostinger :
// une base MariaDB (MySQL), PHP qui sert le site, et (option) la boîte mail de test.
import { spawn, execFileSync } from "node:child_process";
import { existsSync, readdirSync, unlinkSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";
import net from "node:net";

const RACINE = join(dirname(fileURLToPath(import.meta.url)), "..");
const OUTILS = join(process.env.LOCALAPPDATA || "", "limart-outils");
const PHP = join(OUTILS, "php", "php.exe");
const BIN = join(OUTILS, "mariadb", "bin");
const DONNEES = join(OUTILS, "donnees");
const PORT_DB = 3307;
// Les tests (npm test) utilisent leur propre port : ils peuvent tourner pendant que « npm run local » est ouvert.
const PORT_SITE = process.env.NODE_TEST_CONTEXT ? 8001 : 8000;
export const SITE = `http://127.0.0.1:${PORT_SITE}/`;
const MDP_ROOT = "root-local";

const portOuvert = (port) =>
  new Promise((ok) => {
    const s = net.connect(port, "127.0.0.1");
    s.on("connect", () => { s.destroy(); ok(true); });
    s.on("error", () => ok(false));
  });

async function attendrePort(port, ms = 30000) {
  const fin = Date.now() + ms;
  while (Date.now() < fin) { if (await portOuvert(port)) return; await new Promise((r) => setTimeout(r, 300)); }
  throw new Error(`Le service du port ${port} n'a pas démarré`);
}

// Les tests ont leur propre base : ils ne touchent jamais aux œuvres, messages et publicité de « npm run local ».
const BASE = process.env.NODE_TEST_CONTEXT ? "limart_test" : "limart";

export function sql(requete, base = BASE) {
  return execFileSync(join(BIN, "mariadb.exe"), ["-h127.0.0.1", `-P${PORT_DB}`, "-uroot", `-p${MDP_ROOT}`, "--batch", "--skip-column-names", base, "-e", requete], { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] });
}

export async function demarrer({ config = "config.local.php" } = {}) {
  for (const f of [PHP, join(BIN, "mariadbd.exe")]) {
    if (!existsSync(f)) throw new Error(`Outil manquant : ${f} (voir README, section Tests)`);
  }
  const processus = [];

  // Base MariaDB
  if (!existsSync(DONNEES)) {
    execFileSync(join(BIN, "mariadb-install-db.exe"), [`--datadir=${DONNEES}`, `--password=${MDP_ROOT}`], { stdio: "ignore" });
  }
  if (!(await portOuvert(PORT_DB))) {
    processus.push(spawn(join(BIN, "mariadbd.exe"), [`--datadir=${DONNEES}`, `--port=${PORT_DB}`, "--bind-address=127.0.0.1"], { stdio: "ignore" }));
    await attendrePort(PORT_DB);
  }
  sql(`CREATE DATABASE IF NOT EXISTS ${BASE} CHARACTER SET utf8mb4; CREATE USER IF NOT EXISTS 'limart'@'%' IDENTIFIED BY 'limart-local'; GRANT ALL ON ${BASE}.* TO 'limart'@'%';`, "mysql");

  // PHP (serveur intégré) avec les réglages locaux
  if (await portOuvert(PORT_SITE)) throw new Error(`Le port ${PORT_SITE} est déjà utilisé`);
  processus.push(spawn(PHP, ["-c", join(OUTILS, "php", "php.ini"),
    // Comme chez Hostinger : envoi de photos et de vidéos (publicité) jusqu'à 100 Mo.
    "-d", "upload_max_filesize=128M", "-d", "post_max_size=130M", "-d", "max_input_time=300", "-d", "max_execution_time=120", "-S", `127.0.0.1:${PORT_SITE}`, "-t", RACINE], {
    env: { ...process.env, LIMART_CONFIG: join(RACINE, "outils", config) },
    stdio: "ignore",
  }));
  await attendrePort(PORT_SITE);

  return {
    arreter: () => processus.forEach((p) => p.kill()),
  };
}

/** Remet la collection des tests dans son état d'origine (les 7 œuvres) et efface les photos et vidéos créées par les tests. */
export function reinitialiserCollection() {
  // Seuls les fichiers enregistrés dans la base des tests sont effacés (jamais ceux de « npm run local »).
  let fichiers = [];
  for (const q of ["SELECT image FROM oeuvres", "SELECT fichier FROM publicite", "SELECT fichier FROM publicite_photos", "SELECT photo FROM registre_oeuvres", "SELECT signature FROM registre_oeuvres",
    "SELECT fichier FROM registre_medias", "SELECT fichier FROM certificats", "SELECT valeur FROM registre_reglages WHERE cle = 'signature'"]) {
    try { fichiers.push(...sql(q).split(/\r?\n/)); } catch { /* table pas encore créée */ }
  }
  for (const f of fichiers) if (/^(img\/(oeuvres|pub|registre)\/[a-z0-9-]+\.(jpg|png|webp|mp4|webm|mov)|prive\/(signatures|certificats)\/[A-Za-z0-9._-]+\.(png|pdf))$/.test(f.trim())) {
    const chemin = join(RACINE, f.trim());
    if (existsSync(chemin)) unlinkSync(chemin);
  }
  sql("DROP TABLE IF EXISTS oeuvres, connexions_admin, publicite, publicite_photos, securite_admin, registre_oeuvres, registre_compteurs, registre_medias, certificats, registre_provenance, registre_historique, registre_chaine, registre_reglages, verifications_publiques;");
}

export const RACINE_SITE = RACINE;

// Le site s'ouvre en anglais ; les tests vérifient les textes français : chaque navigateur de test choisit le français.
export function navigateurEnFrancais(navigateur) {
  const nouveau = navigateur.newContext.bind(navigateur);
  navigateur.newContext = async (options) => {
    const c = await nouveau(options);
    await c.addInitScript(() => { try { if (!sessionStorage.getItem("test-langue")) { sessionStorage.setItem("test-langue", "1"); if (!localStorage.getItem("limart-langue")) localStorage.setItem("limart-langue", "fr"); } } catch {} });
    await c.addCookies([{ name: "limart_langue", value: "fr", url: SITE }]);
    return c;
  };
  return navigateur;
}

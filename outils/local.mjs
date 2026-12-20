// npm run local : lance le site + la base + la boîte mail de test, puis ouvre le navigateur.
import { exec } from "node:child_process";
import { demarrer, SITE } from "./environnement.mjs";
import "./boite-mail.mjs";

const env = await demarrer();
console.log(`\nSite : ${SITE}\nGestion des œuvres : ${SITE}admin/ (votre mot de passe)\nBoîte mail de test : http://127.0.0.1:5050\n\nCtrl+C pour tout arrêter.`);
exec(`start "" "${SITE}"`);
exec(`start "" "${SITE}admin/"`);
exec(`start "" "http://127.0.0.1:5050"`);

const fin = () => { env.arreter(); process.exit(0); };
process.on("SIGINT", fin);
process.on("SIGTERM", fin);

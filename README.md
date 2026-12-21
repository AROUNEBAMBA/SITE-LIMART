# LIMART, site de la galerie

Site de présentation des œuvres de Lima Bamba. Aucun paiement en ligne : le visiteur envoie une demande, la vente se finalise par e-mail.

## Fonctionnement
1. Le visiteur remplit le formulaire « Contact » (ou clique sur « Acquérir cette œuvre » / « Faire une demande »).
2. `contact.php` vérifie la demande et **l'enregistre dans la base MySQL** de Hostinger (table `demandes`, créée automatiquement au premier envoi).
3. Il **envoie un e-mail à contactlimart@gmail.com**. « Répondre » dans Gmail répond directement au client.
4. La demande garde un `statut` : `envoyee`, ou `erreur` si l'e-mail n'a pas pu partir. Rien n'est perdu : tout reste dans la base (hPanel > Bases de données > phpMyAdmin).

Protections : champs contrôlés et limités, refus des envois venant d'autres sites, piège à robots, 5 demandes maximum par visiteur sur 10 minutes, protection contre les injections (SQL, en-têtes e-mail, HTML). `config.php` (mots de passe) est inaccessible depuis le navigateur.

## Gérer les œuvres (espace de gestion)
Adresse : **https://votre-domaine/admin/**. Connexion en deux étapes (double authentification) :
1. l'adresse e-mail administrateur et le mot de passe (définis dans `config.php`) ;
2. le code à 6 chiffres affiché par l'application **Google Authenticator** du téléphone (il change toutes les 30 secondes et ne sert qu'une fois). Téléphone perdu : saisir à la place l'un des 8 **codes de secours** (chacun ne sert qu'une fois).

**Installer ou refaire la double authentification** (sur l'ordinateur, dans le dossier du site) : `npm run activer-2fa`. Cela crée la clé et les codes de secours dans `config.php` et `outils/config.local.php`, puis ouvre une page avec le QR code à scanner et les codes de secours à imprimer. Nouveau téléphone ou codes de secours perdus : `npm run activer-2fa -- --nouveau` (l'ancienne clé ne marche plus), puis renvoyer `config.php` sur Hostinger.
- **Ajouter une œuvre** : photo (JPEG, PNG ou WebP, depuis l'ordinateur ou le téléphone), titre, dimensions, temps de création, technique, prix, texte. Elle apparaît aussitôt sur le site, avec la même mise en page que les autres, et dans la liste du formulaire de contact.
- **Modifier** : tout se change, y compris la photo (l'ancienne est effacée du serveur).
- **Statut de vente** : « En vente » ou « Vendu », dans la fiche de l'œuvre (Modifier) ou avec le bouton **Marquer vendu / Remettre en vente** de la liste. Une œuvre vendue affiche « Vendu » sur le site ; son bouton « Acquérir cette œuvre » devient « Commander une œuvre sur mesure » et elle n'est plus proposée dans le formulaire de contact.
- **Masquer / Afficher** : retire une œuvre du site sans la supprimer (ex. œuvre vendue ou en exposition).
- **↑ ↓** : change l'ordre d'affichage sur le site.
- **Supprimer** : retire l'œuvre et sa photo du site. Sa fiche au **registre** est conservée (voir ci-dessous).
- **Messages** : tout ce que les visiteurs envoient par le formulaire « Contact » (nom, e-mail, téléphone, œuvre concernée, message) apparaît dans l'onglet **Messages** de l'espace artiste, avec un compteur des nouveaux. Boutons : Répondre par e-mail, Appeler, Marquer comme traité, Supprimer.
  Sur le site, le bouton rouge **« Laisser un message »** (en bas à droite, toujours visible) mène au formulaire. Dans Messages, la ligne « Concerne » indique : *Simple message*, *Commande d'une œuvre sur mesure* ou *Achat du tableau « … »* (bouton « Acquérir cette œuvre »).
- **Publicité** : une affiche « À l'affiche » juste sous « LIMART · Œuvres de Lima Bamba ». Trois choix : **Texte** (titre + message), **Photo** (JPEG, PNG, WebP, 20 Mo max.) ou **Vidéo** (MP4, WebM ou MOV, 100 Mo max. ; elle démarre sans le son, le visiteur peut l'activer). Case « Afficher sur le site » pour la masquer sans l'effacer ; « Supprimer la publicité » efface aussi sa photo ou sa vidéo.

Les photos sont redressées (photos de téléphone) et allégées automatiquement (2400 pixels maximum). Les sept œuvres d'origine sont reprises automatiquement au premier lancement. La connexion est bloquée 15 minutes après 5 erreurs (mot de passe ou code).

## Registre LIMART (matricules et certificats d'authenticité)
Onglet **Registre** de l'espace artiste. Chaque œuvre de la collection, y compris chaque nouvelle œuvre ajoutée, reçoit automatiquement une **fiche brouillon**.

1. **Compléter la fiche** : photo principale, titre, technique, matériaux, dimensions, date de début, **date de finition**, description, informations complémentaires (privées). La **durée** se calcule seule à partir des dates (jours ÷ 30,44, arrondi, au moins 1 mois). Elle peut être corrigée, mais une durée différente du calcul exige une **justification**.
2. **Valider** : le matricule officiel est attribué, sous la forme **LIM-AAAA-MM-DD-NNN** (année et mois de finition, durée en mois, numéro d'ordre). Chaque combinaison année + mois + durée a son propre compteur (001, 002…). Le numéro est garanti unique, même si deux validations ont lieu au même instant. Après validation, **le matricule, les dates et la durée ne peuvent plus jamais être modifiés**, et un numéro n'est jamais réattribué. Une fiche validée ne se supprime pas ; seul un brouillon peut l'être.
3. **Certificat** : PDF A4 sur fond blanc, avec l'identité LIMART, la photo, toutes les informations, la signature de l'artiste (à déposer une fois dans *Registre › Signature de l'artiste*, PNG transparent de préférence), un QR code individuel et une empreinte numérique (SHA-256). **Rééditer** crée une version 2, 3…, avec un motif obligatoire ; l'ancienne version passe à « remplacée ». Un certificat peut aussi être **révoqué**.
4. **Statut de l'œuvre** : enregistrée, **signalée** (ex. vol, litige ; le motif est affiché publiquement) ou **révoquée**.
5. **Provenance** (privée) : ventes et changements de propriétaire. Une déclaration ne compte qu'après votre vérification. Les noms, contacts et prix ne sont jamais publiés.
6. **Photos et vidéos complémentaires**, recherche, filtres par année, mois, durée et statut.

**Historique** : chaque événement (création, modification avec l'avant et l'après, validation, certificat, statut, provenance, retrait du catalogue) est enregistré avec la date, l'heure et l'administrateur. Les événements sont chaînés par empreinte : si quelqu'un modifie ou efface une ligne directement dans la base, le registre affiche une **alerte d'intégrité**.

**Vérification publique** : page **verifier.php** (lien « Vérifier une œuvre » en bas du site, et « Vérifier l'authenticité » sous chaque œuvre validée). On y tape un matricule, on scanne le QR code du certificat, ou on dépose le fichier PDF : un PDF modifié, même d'un seul octet, n'est pas reconnu. Les données privées (provenance, informations complémentaires, motifs de révocation des certificats) n'y apparaissent jamais. Les tentatives sont limitées pour empêcher l'énumération des matricules.

## Vitrine en ligne sur GitHub Pages (gratuite)
Lien à partager : **https://arounebamba.github.io/SITE-LIMART/**

C'est la partie publique du site : la collection, les prix, les statuts En vente / Vendu, l'artiste, les commandes et le contact. GitHub ne fait pas tourner PHP, donc sur ce lien :
- le formulaire de contact ouvre la messagerie du visiteur, avec la demande déjà rédigée pour contactlimart@gmail.com ;
- il n'y a ni espace artiste, ni publicité, ni registre, ni vérification des certificats. Tout cela fonctionnera chez Hostinger.

**Mettre la vitrine à jour** (après un changement d'œuvre, de prix ou de statut dans `index.html`, ou après l'ajout d'une photo dans `img/`) : `npm run publier-vitrine`. Le site en ligne est remplacé une à deux minutes plus tard. Les œuvres ajoutées seulement depuis l'espace artiste local n'y figurent pas tant qu'elles ne sont pas aussi dans la liste de `index.html`.

## Fichiers à envoyer sur Hostinger (dans `public_html`)
- `index.html`, `contact.php`, `oeuvres.php`, `publicite.php`, `verifier.php`
- `config.php` (après l'avoir rempli, voir ci-dessous)
- `.htaccess` (fichier caché : dans le Gestionnaire de fichiers, il apparaît normalement)
- les dossiers `img/` (avec `img/oeuvres/`, `img/pub/`, `img/registre/` et leurs `.htaccess`), `admin/` (avec `registre-actions.php`, `registre-donnees.php`, `registre-vue.php`) et `noyau/` (avec `registre.php`, `certificat.php` et le dossier `vendor/` : PDF et QR code) (le dossier s'appelle `noyau` car Hostinger refuse un dossier nommé `lib`)
- le dossier `prive/` avec son seul fichier `.htaccess` (il recevra les certificats PDF et les signatures ; il est fermé au public)

**Ne pas envoyer** : `outils/`, `tests/`, `node_modules/`, `package.json`, `package-lock.json`, `README.md`, `config.exemple.php`, `.gitignore`.

**GitHub** : `config.php` et `outils/config.local.php` ne sont jamais enregistrés sur GitHub (mots de passe, clé de double authentification). Ils restent sur l'ordinateur ; `config.exemple.php` sert de modèle vide.

## Mise en ligne (une seule fois)

### 1. Base de données
hPanel > **Bases de données** > **Gestion** > créer une base :
- nom : `limart`, utilisateur : `limart`, un mot de passe solide.
- Hostinger ajoute un préfixe (ex. `u123456789_limart`) : noter le **nom complet** de la base et de l'utilisateur.

### 2. Boîte mail d'envoi
hPanel > **E-mails** > créer l'adresse `contact@votre-domaine` (incluse dans l'offre). C'est elle qui envoie les demandes vers contactlimart@gmail.com : les e-mails arrivent ainsi correctement dans Gmail (pas dans les spams).

### 3. Fabriquer le paquet (sur l'ordinateur)
```
npm run preparer-hostinger -- --domaine votre-domaine --db-nom u123456789_limart --db-utilisateur u123456789_limart --db-mdp "mot de passe de la base" --smtp-utilisateur contact@votre-domaine --smtp-mdp "mot de passe de la boîte mail"
```
Cela crée `hostinger/limart-hostinger.zip` : le site complet et un `config.php` déjà rempli. Le mot de passe de l'espace artiste, la clé de double authentification (même application sur le téléphone) et les codes de secours restent **les mêmes** qu'en local. Ce dossier contient des mots de passe : ne jamais le partager ni l'envoyer par e-mail (il n'est pas sur GitHub).

### 4. Envoyer les fichiers
hPanel > **Gestionnaire de fichiers** > `public_html` : supprimer `default.php` s'il existe, envoyer `limart-hostinger.zip`, clic droit > **Extraire** dans `public_html`, puis supprimer le fichier ZIP. Au premier affichage, les tables se créent toutes seules et les 8 œuvres sont en place.
hPanel > **Sécurité > SSL** : vérifier que le certificat est actif et activer **Forcer HTTPS**.
Version de PHP : 8.1 ou plus (hPanel > Avancé > Configuration PHP ; la version par défaut de Hostinger convient).
Pour les vidéos de publicité : dans hPanel > Avancé > Configuration PHP > Options PHP, vérifier que `upload_max_filesize` et `post_max_size` valent au moins **128M** (sinon une vidéo lourde est refusée avec le message « trop lourd pour le serveur »).

### 5. Vérification
Sur le site en ligne, envoyer une demande, puis vérifier :
- l'e-mail arrive dans contactlimart@gmail.com (regarder aussi « Spam » la première fois et marquer « Non spam ») ;
- dans phpMyAdmin, table `demandes` : la ligne est là avec `statut = envoyee`.
- si `statut = erreur`, la colonne `erreur` donne la raison (le plus souvent un mot de passe de boîte mail incorrect dans `config.php`).
- en ouvrant `https://votre-domaine/config.php` dans le navigateur, l'accès doit être refusé (page d'erreur 403) ; de même pour `https://votre-domaine/noyau/commun.php` et `https://votre-domaine/prive/.htaccess` (erreur 403 ou 404 : les certificats et la signature restent privés).
- sur `https://votre-domaine/admin/`, se connecter (mot de passe puis code du téléphone), ajouter une œuvre d'essai avec une photo, vérifier qu'elle apparaît sur le site, puis la supprimer.

## Tests sur l'ordinateur
Outils portables installés dans `%LOCALAPPDATA%\limart-outils` (PHP 8.3 et MariaDB 11.8, même moteur que Hostinger). Rien n'est envoyé à Gmail : les e-mails sont capturés localement.

- `npm test` : 54 tests automatiques (sur le port 8001, avec leurs propres réglages `outils/config.test.php` ; ils peuvent tourner pendant que `npm run local` est ouvert) (formulaire de contact, e-mail, anti-spam, sécurité, panne d'e-mail, visionneuse plein écran, espace de gestion : double authentification, codes de secours, ajout, modification, photos, masquage, ordre, suppression, mot de passe, parcours complets dans Edge). Les tests utilisent leur propre base (`limart_test`) : ils ne touchent jamais aux œuvres, messages et publicité de `npm run local`.
- `npm run local` : lance le site sur http://127.0.0.1:8000, l'espace de gestion sur http://127.0.0.1:8000/admin/ (avec votre mot de passe ; les tests utilisent `outils/config.test.php`) et la boîte mail de test sur http://127.0.0.1:5050. Ctrl+C pour arrêter.

## Modifier
- Adresse qui reçoit les demandes : `destinataire` dans `config.php`.
- Œuvres, prix, textes, photos : depuis l'espace de gestion `/admin/` (le tableau `W` dans `index.html` ne sert plus que de secours si la base est inaccessible).

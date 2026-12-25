# 🕒 Kintai

🌐 [English](../../README.md) · **Français** · [日本語](README.ja.md)

**Gestion open-source des plannings, du pointage et des ressources humaines pour les entreprises multi-magasins.**

[![Version](https://img.shields.io/github/v/release/AudricSan/Kintai?include_prereleases&label=version&color=purple)](https://github.com/AudricSan/Kintai/releases)
[![License: AGPL v3](https://img.shields.io/badge/license-AGPL--3.0-blue.svg)](../../LICENSE)
[![PHP Version](https://img.shields.io/badge/php-%3E%3D%208.3-8892bf.svg)](https://php.net)
[![Tests](https://github.com/AudricSan/Kintai/actions/workflows/tests.yml/badge.svg)](https://github.com/AudricSan/Kintai/actions/workflows/tests.yml)
[![Architecture](https://img.shields.io/badge/architecture-custom%20MVC-orange.svg)]()

Kintai est le pont entre le tableur et l'ERP d'entreprise : planning, pointage, congés, échanges de shifts, bourse aux shifts ouverts, rapports journaliers et estimation de la paie pour les entreprises de retail et d'hôtellerie-restauration gérant plusieurs magasins — auto-hébergé, sur votre propre infrastructure, avec vos propres données.

> **Statut : pré-1.0.** Kintai est fonctionnel, mais l'API et le schéma de données peuvent encore évoluer avant une version stable `1.0.0`. Voir [CHANGELOG.fr.md](CHANGELOG.fr.md) et [Publier une version (wiki)](https://github.com/AudricSan/Kintai/wiki/Publier-une-version) pour le schéma de version.

---

## Pourquoi Kintai

- **Vous restez propriétaire de vos données.** Pas de boîte noire multi-tenant : chaque déploiement est une instance dédiée avec sa propre base de données. Hébergez-la sur votre serveur avec un `git clone` — aucun verrouillage propriétaire.
- **Pensé pour le multi-magasin réel.** Fuseaux horaires, devises, règles de pause et seuils de sous-effectif par magasin, fonctionnalités activables individuellement — pas un outil mono-site étiré pour l'occasion.
- **Prêt pour le Japon, utilisable partout.** Export PDF compatible CJK, ordre des noms `姓 名`, affichage JPY/EUR/USD, traductions FR/EN/JA incluses — pensé pour les usages du retail japonais mais utilisable ailleurs.
- **Modulaire par conception.** Un cœur PHP 8.3 sur mesure et léger (pas de Laravel, pas de Symfony, Eloquent comme seul emprunt) gère le planning, les utilisateurs, les magasins et l'authentification ; tout le reste — rapports journaliers, messagerie, échanges de shifts, paie — est livré en bundles autonomes, activables séparément. Désactivez ce dont vous n'avez pas besoin, gardez l'instance légère, ou [écrivez votre propre bundle](https://github.com/AudricSan/Kintai/wiki/Creer-un-bundle). Voir [Architecture technique (wiki)](https://github.com/AudricSan/Kintai/wiki/Architecture-technique).
- **Réellement testé.** Plus de 3 000 tests PHPUnit couvrant le cœur, les repositories et les contrôleurs, exécutés à chaque push via GitHub Actions.

---

## Fonctionnalités

**Planning & shifts** — CRUD des shifts et des types de shift (types partagés entre magasins via une table pivot), vues liste/calendrier/semaine/jour/timeline Gantt, glisser-déposer, actions en masse, export imprimable de la timeline, détection des chevauchements, import Excel avec analyse visuelle et score de confiance.

**Temps & présence** — Pointage d'arrivée et de départ avec chronomètre en direct, édition du pointage par les administrateurs, estimation automatique du salaire à partir des shifts, pauses, taux horaires et déductions par un calculateur unique.

**Shifts ouverts & échanges** — Les employés se portent candidats aux shifts non attribués ou demandent un échange direct à un collègue ; les managers approuvent ou refusent, avec contrôle automatique des conflits.

**Congés & disponibilités** — Déclaration hebdomadaire des disponibilités et demandes de congé, avec approbation par les managers.

**Espace employé** — Tableau de bord personnalisé, flux iCal, pointage autonome.

**Documents RH** — Rapports d'embauche générés à la création d'un employé, rapports de démission et de départ, rapports de salaire avec remplissage automatique de la période et export PDF.

**Photos de magasin** — Envoi et suivi hebdomadaires de photos de la surface de vente, avec regroupement automatique des envois du même jour.

**Communication** — Messagerie interne par fils de discussion (mise à jour en direct via SSE), centre de notifications avec toasts, statut lu/non lu et notifications push optionnelles (Firebase Cloud Messaging).

**Rapports journaliers** — Rapports KPI par magasin (ventes, clients, coût de personnel) avec workflow brouillon → soumis → validé, export PDF (mPDF, polices CJK), validation automatique planifiée et envoi par e-mail.

**Contrôle d'accès** — Rôles et permissions en base de données (RBAC), attribuables par magasin ou globalement, vérifiés par des middlewares dédiés sur les routes web et API.

**API REST** — Versionnée (`/api/v1`), authentification par token Bearer, pagination, couvrant toutes les ressources du cœur et les endpoints propres à chaque bundle. Référence : [Référence API (wiki)](https://github.com/AudricSan/Kintai/wiki/Reference-API).

**PWA installable** — Ajout à l'écran d'accueil, page hors ligne et interface mise en cache pour les connexions instables.

**Exploitation** — Mise à jour en un clic depuis les Releases GitHub (avec barre de progression et filet de sécurité backup/rollback automatique), sauvegarde/restauration SQLite/MySQL, endpoints cron protégés par token pour les planificateurs externes.

Détail complet dans [Architecture technique (wiki)](https://github.com/AudricSan/Kintai/wiki/Architecture-technique) et [Stratégie base de données (wiki)](https://github.com/AudricSan/Kintai/wiki/Strategie-base-de-donnees).

---

## Rôles & workflows

| Rôle | Périmètre |
| :--- | :--- |
| Owner | Tous les magasins, journal d'audit, configuration globale, gestion des bundles et des rôles |
| Manager/admin magasin | Planning, personnel, congés, échanges, rapports et statistiques de son ou ses magasins |
| Staff | Son propre planning, pointage, congés, échanges, shifts ouverts, messages |

Des permissions fines, en plus de ces rôles, se règlent par instance — voir « Contrôle d'accès » ci-dessus.

Flux typique : shifts créés ou importés → conflits vérifiés → employés notifiés → présence pointée → rapports journaliers validés → paie estimée.

---

## Démarrage

### Prérequis

- PHP 8.3+, Composer 2.x. Laissez le JIT d'OPcache désactivé (réglage par défaut de PHP) : avec PHP 8.3, il peut faire planter le serveur.
- `pdo_sqlite` ou `pdo_mysql`, `mbstring`, `gd`, `intl`

### Installation locale

```bash
git clone https://github.com/AudricSan/Kintai.git
cd Kintai
composer install
php -S 127.0.0.1:8000 -t public
```

Ouvrir ensuite `http://127.0.0.1:8000/install.php` — l'installateur web crée `config/database.local.php`, exécute les migrations, crée le compte administrateur, enregistre la langue de l'instance choisie (`APP_LOCALE` dans `.env`, modifiable ensuite dans les paramètres de l'instance), vous connecte et ouvre l'assistant de configuration (`/admin/setup`) : saisissez une clé de licence ou continuez avec le plan gratuit, puis choisissez les bundles (fonctionnalités) à installer — autant que votre licence le permet (4 en plan gratuit). Ils sont téléchargés depuis le catalogue de bundles ; ceux qui n'ont pas pu être installés sont listés pour être réessayés depuis le catalogue. L'installateur vérifie les prérequis du serveur (version de PHP, extensions, dossiers inscriptibles) avant toute écriture, et une installation qui échoue est entièrement annulée : il suffit d'en corriger la cause et de recommencer.

L'installateur enregistre aussi l'adresse depuis laquelle vous installez comme **URL publique** de l'instance, utilisée pour les liens des e-mails (réinitialisation du mot de passe). Vérifiez-la dans les réglages Owner (`/admin/owner-settings`) si les utilisateurs accèdent à Kintai par une autre adresse ; la variable d'environnement `APP_URL`, si elle est définie, prime. Sans URL publique, les e-mails de réinitialisation ne partent pas et l'Owner voit un avertissement.

Pour installer sans navigateur (déploiement scripté), `scripts/provision.php` fait la même chose en ligne de commande — SQLite par défaut, sinon `--db-driver=mysql` et les options `--db-*`, avec les variables d'environnement en repli (voir l'en-tête du script). Passez `--app-url`, puisqu'aucune adresse de requête ne permet d'en déduire l'URL publique. L'instance est en anglais sauf `--locale=fr` ou `--locale=ja` (même choix par défaut que l'installateur web) :

```bash
php scripts/provision.php --admin-email=admin@example.com --admin-password='…' --app-url=https://kintai.example.com
```

### Serveur web

Seul `public/` doit être servi. Faites-y pointer la racine de documents du serveur web (`DocumentRoot` d'Apache, `root` de nginx) — jamais la racine du dépôt, sous peine de rendre `.env`, `storage/app/database.sqlite`, les sauvegardes et le code source téléchargeables. `php -S … -t public` le fait déjà. Sous Apache, si le serveur (ou le dossier `www/` d'un hébergement mutualisé) pointe malgré tout sur la racine du dépôt, un `.htaccess` à la racine réécrit de façon transparente chaque requête vers `public/` — l'URL reste propre, rien en dehors de `public/` n'est accessible, et cela fonctionne aussi depuis un sous-dossier (`/Kintai/`). `storage/.htaccess` ne bloque que les sous-dossiers techniques qui existent réellement (`app`, `backups`, `bundles`, `cache`, `logs`, `uploads`) : Apache le lit pour l'adresse `/storage/…` d'origine, *avant* cette réécriture, et un blocage total répondrait 403 aux photos et avatars servis par la route à accès contrôlé `/storage/{path}`. nginx n'a pas d'équivalent, son `root` doit donc être correct.

Sous Apache, `public/.htaccess` redirige toute requête en HTTP simple vers HTTPS (301), sauf les hôtes de développement local (`localhost`, `127.x`, `[::1]`, `*.test`, `*.localhost`, adresses de réseau privé) et les requêtes déjà marquées HTTPS par un proxy ou un hébergeur qui termine lui-même le TLS (`X-Forwarded-Proto: https`). Servez le site de production en HTTPS avec un certificat valide.

### Mise à jour

```bash
php scripts/db-migrate.php --dry-run   # aperçu des migrations en attente
php scripts/db-migrate.php             # les applique
```

Les Owners peuvent aussi lancer une mise à jour en un clic depuis `/admin/update`, en choisissant un canal (stable/bêta/alpha) : elle récupère la Release GitHub correspondante, sauvegarde d'abord la base et le code, et affiche une progression en direct.

---

## Stack technique

PHP 8.3 MVC sur mesure — pas de Laravel, pas de Symfony — avec `illuminate/database` (Eloquent) comme seule dépendance ORM. SQLite ou MySQL, interchangeables via la config. Vues PHP server-side, CSS/JS vanilla modulaire, aucun bundler.

```
public/index.php        → front controller
src/Core/                → framework : conteneur DI, router, middlewares, repositories, services
src/Contract/            → contrat versionné entre le cœur et les bundles
storage/bundles/         → bundles installés (DailyReport, Messaging, ShiftSwap, TimeOff…), chacun venant de son propre dépôt
src/UI/                  → contrôleurs Web + API, vues PHP
public/assets/           → CSS/JS modulaire, aucun build
database/migrations/php/ → migrations Eloquent, SQLite + MySQL depuis un seul schéma
```

Pour aller plus loin : [Architecture technique (wiki)](https://github.com/AudricSan/Kintai/wiki/Architecture-technique) · [Stratégie base de données (wiki)](https://github.com/AudricSan/Kintai/wiki/Strategie-base-de-donnees) · [Multi-locataire (wiki)](https://github.com/AudricSan/Kintai/wiki/Multi-locataire)

---

## Contribuer

Les contributions sont bienvenues — rapports de bugs, idées de fonctionnalités et pull requests.

```bash
composer install
./vendor/bin/phpunit
```

Lire [CONTRIBUTING.fr.md](CONTRIBUTING.fr.md) pour les conventions de code (types stricts, injection par constructeur, workflow Git) avant d'ouvrir une PR, et [SECURITY.fr.md](SECURITY.fr.md) pour signaler une vulnérabilité en privé plutôt que via une issue publique.

---

## Roadmap

**Prochainement**
- [ ] Application mobile native pour employés et managers — l'API de notifications push (tokens d'appareil, relais Firebase Cloud Messaging) est déjà en place
- [ ] Superposition visuelle des conflits directement sur la timeline
- [ ] Tests ciblés sur la paie, les échanges, les shifts ouverts et les notifications

**Plus tard**
- [ ] Export paie CSV/XML
- [ ] Webhooks sortants (Slack, LINE, Teams)
- [ ] Langues supplémentaires pour l'interface web (actuellement FR/EN/JA)
- [ ] Tableau de bord d'analytique et de reporting multi-magasins

Historique complet dans [CHANGELOG.fr.md](CHANGELOG.fr.md).

---

## Licence

[GNU Affero General Public License v3.0](../../LICENSE). Vous êtes libre d'utiliser, modifier et redistribuer Kintai, y compris commercialement — mais toute version modifiée exploitée comme service réseau doit rendre son code source disponible. Voir [LICENSE](../../LICENSE) pour le texte complet.

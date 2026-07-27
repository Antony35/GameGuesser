# GameGuesser — Cahier des charges

## 1. Pitch du projet

**GameGuesser** est un jeu web où le joueur doit deviner le nom d'un jeu vidéo à partir d'une image de couverture qui se révèle progressivement, case par case, façon "Who's that Pokémon". Le joueur enchaîne plusieurs manches par session, cumule un score, et peut consulter ses parties précédentes une fois connecté.

Les données des jeux (titre, image, genre, année, plateforme...) proviennent de l'API **RAWG.io**, importées en base via une commande Symfony et/ou un panel d'administration.

**Objectif pédagogique** : le projet sert de support d'apprentissage de Symfony. La couverture des contraintes imposées est tracée en [§12](#12-couverture-des-contraintes-du-projet).

---

## 2. Mécanique de jeu

### 2.1 Révélation de l'image

- L'image du jeu est découpée en une grille **fixe de 5×5 = 25 cases**.
- Toutes les cases sont initialement masquées (overlay CSS : une grille de 25 `<div>` opaques au-dessus de l'image).
- **Durée totale de la manche : 45 secondes**, soit **une case révélée toutes les 1,8 s** (`45 / 25`).
- L'ordre de révélation des cases est **aléatoire côté client** (le serveur ne raisonne que sur le *nombre* de cases révélées, jamais sur lesquelles — inutile de le persister).
- Le joueur répond via un **champ texte libre** avec tolérance orthographique (voir [§2.2](#22-validation-de-la-réponse--champ-libre-avec-tolérance)).
- Bouton **"Je ne sais pas"** : passe immédiatement la manche → révèle l'image complète + le titre, score = 0, manche suivante.
- Si les 45 s s'écoulent sans réponse correcte → même comportement (0 point, réponse affichée), passage automatique à la manche suivante.

> **Décision structurante — le serveur est l'autorité.** Le timer JS n'est qu'un affichage. Le nombre de cases révélées, la validation de la réponse et le score sont **recalculés côté serveur** à partir de `Round.startedAt` (voir [§2.4](#24-modèle-dexécution-serveur-autoritaire)). Le titre du jeu ne quitte jamais le serveur avant la fin de la manche.

### 2.2 Validation de la réponse : champ libre avec tolérance

Deux modes de jeu sont prévus à terme (texte libre / QCM), on démarre avec le **champ libre**.

**Étape 1 — Normalisation** (appliquée à la saisie du joueur ET au titre en base) :

1. minuscules ;
2. suppression des accents (translittération ASCII) ;
3. **conversion des chiffres romains en chiffres arabes** (`vii` → `7`) — neutralise l'écart d'écriture `Final Fantasy VII` / `Final Fantasy 7` ;
4. suppression de la ponctuation, réduction des espaces multiples, trim ;
5. suppression d'un article en début de chaîne (`the `, `le `, `la `, `les `).

**Étape 2 — Candidats acceptables.** Un titre à sous-titre doit pouvoir être trouvé par son sous-titre seul. Le titre en base est découpé sur `:`, `-`, `–`, et chaque segment normalisé (plus le titre complet) devient un **candidat** :

```
"The Legend of Zelda: Breath of the Wild"
  → candidats : "legend of zelda breath of the wild"
                "legend of zelda"
                "breath of the wild"      ← une saisie de ce segment est acceptée
```

Les segments de moins de 4 caractères après normalisation sont écartés (évite d'accepter `"II"` pour `"Portal II"`).

**Étape 3 — Distance de Levenshtein** entre la saisie normalisée et chaque candidat, avec un **seuil proportionnel à la longueur du candidat** :

| Longueur du candidat | Fautes tolérées |
|---|---|
| ≤ 5 caractères | 0 (exact) |
| 6 à 10 caractères | 1 |
| 11 à 15 caractères | 2 |
| > 15 caractères | 3 |

**Garde-fou numérique** : si la saisie et le candidat ne diffèrent **que par des chiffres** (`final fantasy 7` vs `final fantasy 8`), le seuil est **plafonné à 0**. Sans cela, le seuil de 3 sur un titre long accepterait un opus pour un autre.

La réponse est acceptée si **au moins un candidat** satisfait son seuil.

**Notes d'implémentation** :
- `levenshtein()` de PHP opère sur les **octets**, pas les caractères : la normalisation (étape 1) doit avoir produit de l'ASCII pur avant l'appel.
- `levenshtein()` **échoue au-delà de 255 octets** : tronquer les chaînes normalisées à 255 par sécurité.

Toute cette logique est isolée dans **`AnswerValidator`** (aucune dépendance à Doctrine ni au HTTP → 100 % testable en unitaire, voir [§11](#11-tests)).

*(Mode QCM : extension future — le joueur choisirait parmi 4 titres proposés.)*

### 2.3 Scoring

**Barème linéaire, aligné sur la grille** : 25 cases × 40 points = 1000 points, le score atteint donc 0 exactement à la fin des 45 secondes.

```
score = max(0, 1000 - 40 * revealedTiles)
```

| Cases révélées | 0 | 5 | 10 | 13 | 20 | 25 |
|---|---|---|---|---|---|---|
| Score | 1000 | 800 | 600 | 480 | 200 | 0 |

- Pas de "bonus rapidité" séparé : il ferait doublon avec la décroissance.
- 0 point si la manche n'est pas trouvée (timeout ou "Je ne sais pas").
- Le barème vit dans **`ScoreCalculator`** (constantes injectées depuis `services.yaml`, pas de valeurs en dur).

### 2.4 Modèle d'exécution serveur-autoritaire

| Moment | Ce que fait le serveur |
|---|---|
| Affichage de l'écran de manche (`GET`) | Si `Round.startedAt` est `null`, le fixe à `now()` (opération idempotente). Rend le HTML **sans le titre du jeu**. |
| Soumission d'une réponse (`POST`, AJAX) | `elapsed = now() - round.startedAt` → `revealedTiles = min(25, floor((elapsed - 0.3s) / 1.8s))` (les 300 ms de grâce absorbent la latence réseau). Puis `AnswerValidator`, puis `ScoreCalculator`. Répond en JSON. |
| Abandon / timeout (`POST`) | Score 0, statut de la manche figé, **le titre est renvoyé à ce moment-là seulement**. |
| Manche déjà terminée | Toute nouvelle soumission est rejetée (409) — empêche de rejouer une manche pour améliorer son score. |

**Anti-spoiler de l'image** : les URLs RAWG contiennent le slug du jeu (`media.rawg.io/.../the-witcher-3.jpg`) — l'inspecteur du navigateur donnerait la réponse. L'image est donc servie par une **route proxy à URL neutre** : `GET /play/{session}/round/{number}/image`. À l'import, la couverture est téléchargée dans un répertoire **non public** (`var/covers/{rawgId}.jpg`) ; le proxy la renvoie en `BinaryFileResponse` (repli : streaming via HttpClient si le fichier local est absent).

**Contrôle d'accès (IDOR)** : une `GameSession` est accessible uniquement par son propriétaire. Un **Voter** `GameSessionVoter` (attribut `PLAY`) autorise si `session.user === user` (joueur connecté) **ou** `session.sessionId === request.session.id` (invité). Sans ce contrôle, changer `{session}` dans l'URL donnerait accès aux parties d'autrui.

### 2.5 Déroulé technique côté front

JS (Stimulus) gère uniquement l'**affichage** :
- timer visuel et révélation progressive des cases (`setInterval` de 1,8 s, retrait d'un overlay à chaque tick) ;
- soumission de la réponse en **AJAX** (`fetch`) vers le contrôleur, sans rechargement ;
- mise à jour du score affiché à partir de la valeur **renvoyée par le serveur** (jamais calculée localement).

---

## 3. Rôles utilisateurs & authentification

| Rôle | Droits |
|---|---|
| **Visiteur** (non connecté) | Peut jouer en mode invité : la partie **est persistée** (nécessaire au calcul serveur du score) mais rattachée à l'id de session, **exclue du classement** et de tout historique. Consulte le classement public. |
| **Joueur** (`ROLE_USER`) | Compte via Symfony Security (login / register / logout). Historique de ses parties, apparaît dans le classement. |
| **Admin** (`ROLE_ADMIN`) | Panel d'administration : import RAWG, CRUD des jeux, statistiques globales. |

- Authentification via `symfony/security-bundle` : `form_login` classique, hachage des mots de passe (`PasswordHasher`), `remember_me` optionnel.
- Le premier `ROLE_ADMIN` est créé par la commande **`app:create-admin`** (le bundle de fixtures n'est pas installé — l'ajouter reste une option si des jeux de démo deviennent utiles).
- Les parties d'invités sont purgeables par une commande **`app:purge-parties`** (parties sans utilisateur plus vieilles que N jours).

---

## 4. Modèle de données

> **Convention de nommage.** Ce cahier des charges est rédigé en français, mais **le code est intégralement en anglais** : classes, propriétés, méthodes, variables, noms de routes, classes CSS **et URLs publiques** (le site pourra être traduit en anglais plus tard). Seuls le texte affiché à l'utilisateur et les commentaires pédagogiques restent en français. Correspondance :
>
> | Spec (fr) | Code (en) |
> |---|---|
> | `Jeu` | `Game` |
> | `Genre` | `Genre` |
> | `Plateforme` | `Platform` |
> | `Partie` | `GameSession` |
> | `Manche` | `Round` |
> | `Utilisateur` | `User` |
> | `PartieManager` | `GameSessionManager` |
> | `PartieVoter` | `GameSessionVoter` |

### `Game`
- `id`
- `title` (string)
- `slug` (string, unique)
- `rawgId` (int, unique, **nullable** — clé d'idempotence de l'import ; nul pour les jeux saisis à la main)
- `imageUrl` (string, nullable — URL RAWG d'origine, conservée pour re-téléchargement)
- `localImage` (string, nullable — nom de fichier dans `var/covers/`, cf. [§2.4](#24-modèle-dexécution-serveur-autoritaire))
- `releaseYear` (int, **nullable** — RAWG expose `released` en date complète, parfois absente)
- relation **ManyToMany** vers `Genre`
- relation **ManyToMany** vers `Platform`

Un jeu **sans image exploitable est inutilisable** par le jeu : ces jeux sont écartés à l'import et le tirage aléatoire exclut `localImage IS NULL`.

### `Genre`
- `id`, `name`, `rawgId` (unique, nullable)
- relation ManyToMany inverse vers `Game`

### `Platform`
- `id`, `name`, `rawgId` (unique, nullable)
- relation ManyToMany inverse vers `Game`

### `GameSession` (une partie)
- `id`
- `user` (ManyToOne vers `User`, **nullable** — partie d'invité)
- `sessionId` (string, nullable — rattachement d'une partie d'invité, cf. `GameSessionVoter`)
- `totalScore` (int — somme des manches, figée à la clôture)
- `startedAt`, `endedAt` (nullable)
- `status` : **enum PHP** `GameSessionStatus { InProgress, Finished, Abandoned }`
- relation **OneToMany** vers `Round` (`orderBy: {number: ASC}`, `cascade: persist`)

### `Round` (une manche)
- `id`
- `gameSession` (ManyToOne vers `GameSession`)
- `game` (ManyToOne vers `Game`)
- `number` (int, 1 à 5 — **requis par la route `/round/{number}`**, contrainte d'unicité `(gameSession, number)`)
- `startedAt` (nullable — fixé au premier affichage de la manche, base du calcul serveur)
- `endedAt` (nullable)
- `status` : **enum PHP** `RoundStatus { Pending, InProgress, Found, Failed, Skipped }` — distingue le timeout (`Failed`) de l'abandon volontaire (`Skipped`), ce qu'un simple booléen ne permettait pas
- `revealedTiles` (int, nullable — nombre de cases dévoilées au moment de la réponse)
- `score` (int, défaut 0)
- `submittedAnswer` (string, nullable — historique)

### `User` (généré par `make:user`)
- `id`, `email` (unique), `password` (haché), `roles` (json), `nickname` (unique — affiché au classement)

**Ressources exposées (contrainte du projet) :**
1. **`Game`** — CRUD complet côté admin (lecture publique, création / édition / suppression réservées `ROLE_ADMIN`).
2. **`GameSession`** — création (lancement), lecture (historique joueur, détail d'une partie), mise à jour (au fil des manches).

---

## 5. Pages / routes

URLs en anglais, comme le reste du code : le site pourra être traduit plus tard sans casser les liens.

| Méthode | Route | Nom de route | Accès | Description |
|---|---|---|---|---|
| `GET` | `/` | `app_home` | public | Accueil, présentation, bouton "Jouer" |
| **`POST`** | `/play` | `app_play_start` | public | Crée une `GameSession` + ses 5 `Round`, redirige vers la manche 1 |
| `GET` | `/play/{session}/round/{number}` | `app_play_round` | `PLAY` | Écran de jeu (grille + timer + champ réponse) — **sans le titre dans le HTML** |
| `GET` | `/play/{session}/round/{number}/image` | `app_play_image` | `PLAY` | Proxy d'image à URL neutre |
| `POST` | `/play/{session}/round/{number}/answer` | `app_play_answer` | `PLAY` | Soumission AJAX → JSON `{correct, score, revealedTiles, title?}` |
| `POST` | `/play/{session}/round/{number}/skip` | `app_play_skip` | `PLAY` | "Je ne sais pas" / timeout → JSON avec le titre |
| `GET` | `/play/{session}/result` | `app_play_result` | `PLAY` | Récap de la partie terminée |
| `GET` | `/leaderboard` | `app_leaderboard` | public | Classement |
| `GET`/`POST` | `/login`, `/register` | `app_login`, `app_register` | public | Authentification |
| `POST` | `/logout` | `app_logout` | `ROLE_USER` | Déconnexion |
| `GET` | `/profile` | `app_profile` | `ROLE_USER` | Historique des parties du joueur |
| `GET` | `/admin/games` (+ `/new`, `/{id}/edit`, `/{id}` DELETE) | `app_admin_game_*` | `ROLE_ADMIN` | CRUD des jeux |
| `GET`/`POST` | `/admin/import` | `app_admin_import` | `ROLE_ADMIN` | Formulaire d'import RAWG (nombre de jeux, filtre genre/plateforme) |

**Pourquoi `POST /play`** : créer une entité sur un `GET` est un effet de bord sur une méthode censée être sûre — et **Turbo Drive (installé) précharge les liens au survol**, ce qui remplirait la base de parties fantômes. Le bouton "Jouer" est donc un `<form method="post">`.

**Classement** : meilleur `totalScore` par utilisateur, parmi les sessions `Finished` avec `user IS NOT NULL`, top 20 — requête dédiée dans `GameSessionRepository` (DQL / QueryBuilder, pas de tri en PHP).

---

## 6. Services métier (logique isolée, hors contrôleurs)

- **`GameImportService`** : appelle l'API RAWG (`HttpClient`), mappe le JSON vers `Game` / `Genre` / `Platform`, télécharge la couverture dans `var/covers/`, ignore les doublons (`rawgId`) et les jeux sans image, persiste. Utilisé **à l'identique** par la commande console et par le contrôleur admin. Retourne un DTO `ImportResult { imported, skipped, errors }`.
- **`AnswerValidator`** : normalisation + candidats + Levenshtein ([§2.2](#22-validation-de-la-réponse--champ-libre-avec-tolérance)). Sans dépendance externe.
- **`ScoreCalculator`** : score d'une manche à partir du nombre de cases révélées ([§2.3](#23-scoring)).
- **`RevealCalculator`** : convertit un temps écoulé en nombre de cases révélées (`floor`, grâce de 300 ms, plafond 25) — c'est la pièce anti-triche, isolée pour être testée.
- **`GameSessionManager`** : orchestration — tirage aléatoire de 5 jeux distincts (`ORDER BY RANDOM()` côté SQL, exclusion des jeux sans image), création des manches numérotées, enregistrement d'une réponse, calcul du score total, transitions de statut, clôture des manches restées `InProgress` au-delà du délai.

*(L'ancien `ImageGridService` est supprimé : il servait à faire varier la grille "selon la difficulté", ce qui contredit la décision d'une grille fixe 5×5. Aucune notion de difficulté n'existe dans le projet.)*

---

## 7. Intégration API RAWG + commande Symfony

- Commande : `php bin/console app:import-games --limit=50 --genre=action`
  - appelle `GameImportService` ;
  - barre de progression (`ProgressBar`) ;
  - affiche le nombre de jeux importés / ignorés (doublons, sans image).
- **Pagination obligatoire** : RAWG plafonne `page_size` à **40** — un `--limit=50` implique donc 2 requêtes. La boucle de pagination vit dans le service, pas dans la commande.
- **Panel admin web** : le formulaire `/admin/import` appelle le **même service** — zéro duplication de logique.
- Clé API via variable d'environnement `RAWG_API_KEY` (à ajouter dans `.env`, valeur réelle dans `.env.local` non commité), injectée en paramètre du service — jamais en dur. RAWG attend la clé en paramètre de requête `?key=`.
- Le plan gratuit de RAWG **exige une attribution** : mention "Powered by RAWG" avec lien dans le footer.
- L'appel réseau doit gérer les échecs (timeout, 401 clé invalide, 429 quota) : `try/catch` sur `TransportExceptionInterface`, message d'erreur remonté à l'admin, log Monolog.

---

## 8. Assets (JS / CSS)

- **CSS** : grille de révélation (CSS `grid` + overlay par case), barre de progression du timer, thème du jeu. CSS maison dans `assets/styles/`, importé par `assets/app.css`.
- **JS** (Stimulus, déjà intégré via AssetMapper + StimulusBundle) :
  - `reveal_controller.js` : timer, révélation progressive, appel `fetch` de la réponse, mise à jour du score renvoyé par le serveur ;
  - le contrôleur reçoit ses paramètres par `data-*-value` (URL de soumission, durée, nombre de cases) — pas d'URL en dur dans le JS.
- **Points d'attention Turbo** (`symfony/ux-turbo` est installé) :
  - Turbo Drive conserve le DOM entre navigations : nettoyer les `setInterval` dans `disconnect()` du contrôleur Stimulus, sinon les timers s'empilent de manche en manche ;
  - désactiver le prefetch sur les liens à effet de bord (`data-turbo-prefetch="false"`).
- **CSRF sur l'AJAX** : la protection CSRF sans état est active (`csrf_protection_controller.js`). Les `fetch` en `POST` doivent transmettre le token ; à défaut, exempter explicitement ces routes — mais pas par oubli.

---

## 9. Composants Twig & héritage

- `base.html.twig` : layout général (nav, footer, blocks `stylesheets` / `javascripts` / `body`).
- Héritage : **toutes** les pages étendent `base.html.twig`. `admin/base.html.twig` étend lui-même le layout racine (héritage à deux niveaux).
- **Composants réutilisables** — deux niveaux volontairement distincts :
  - *Twig Components* (`symfony/ux-twig-component`, **à installer** — il ne fait pas encore partie des dépendances) pour les composants porteurs de logique : `ScoreBadge`, `CarteJeu`, `GrilleRevelation` ;
  - simples `{% include %}` pour les fragments statiques : `_nav.html.twig`, `_footer.html.twig`, `_flash_messages.html.twig`.

*(Si l'ajout d'une dépendance n'est pas souhaité, tout peut se faire en `{% include %}` avec paramètres — la contrainte "composants Twig" est satisfaite dans les deux cas, mais les Twig Components sont plus proches de ce qui se pratique aujourd'hui.)*

---

## 10. Stack technique (état réel du projet)

| Brique | Version installée |
|---|---|
| PHP | ≥ 8.4 |
| Symfony | **8.1** (pas une LTS — les LTS sont 6.4 / 7.4 ; le squelette installé est en 8.1) |
| Base de données | **PostgreSQL 16** (via `compose.yaml`, `DATABASE_URL` déjà configurée) |
| ORM | Doctrine ORM 3.6 + DoctrineBundle 3.3 + Migrations 4.0 |
| Templates | Twig 3 (+ `twig/extra-bundle`) |
| Sécurité | `symfony/security-bundle` |
| HTTP sortant | `symfony/http-client` |
| Assets | **AssetMapper** + StimulusBundle + UX Turbo (pas de Webpack Encore) |
| Console | `symfony/console` |
| Tests | PHPUnit 13 + browser-kit + css-selector |
| Dev | maker-bundle, web-profiler, debug-bundle |

À installer au fil du projet : `symfony/ux-twig-component` ([§9](#9-composants-twig--héritage)), éventuellement `doctrine/doctrine-fixtures-bundle`.

---

## 11. Tests

Le socle PHPUnit est déjà en place — l'utiliser, c'est peu de travail pour beaucoup de valeur :

- **Unitaires** (sans base) : `AnswerValidator` (accents, articles, sous-titres, chiffres romains, garde-fou numérique, seuils limites), `ScoreCalculator` (0 / 25 cases / bornes), `RevealCalculator` (grâce, plafond).
- **Fonctionnels** (`WebTestCase`) : accès refusé à `/admin/*` sans `ROLE_ADMIN`, accès refusé à la partie d'un autre joueur (le test qui prouve que l'IDOR est fermé), inscription puis connexion.

---

## 12. Couverture des contraintes du projet

| Contrainte | Où c'est couvert |
|---|---|
| App web retournant du HTML | Twig, toutes les routes de [§5](#5-pages--routes) |
| Au moins deux ressources exposées | `Game` (CRUD admin) et `GameSession` (create / read / update) — [§4](#4-modèle-de-données) |
| Au moins un traitement de formulaire | Formulaires Symfony **avec validation et CSRF** : `RegistrationFormType`, `JeuType`, `RawgImportType` — [§5](#5-pages--routes), [§7](#7-intégration-api-rawg--commande-symfony) |
| Assets (JS, CSS) | AssetMapper + Stimulus + CSS maison — [§8](#8-assets-js--css) |
| BDD relationnelle, ORM, Entity, Doctrine, migrations | PostgreSQL 16, 6 entités dont 2 ManyToMany, migrations versionnées — [§4](#4-modèle-de-données), [§10](#10-stack-technique-état-réel-du-projet) |
| Composants Twig et héritage | `base.html.twig` + héritage à 2 niveaux + Twig Components — [§9](#9-composants-twig--héritage) |
| Authentification | `security-bundle`, `form_login`, 3 rôles, `GameSessionVoter` — [§3](#3-rôles-utilisateurs--authentification), [§2.4](#24-modèle-dexécution-serveur-autoritaire) |
| Services | 5 services métier injectés, aucune logique dans les contrôleurs — [§6](#6-services-métier-logique-isolée-hors-contrôleurs) |
| *Aller plus loin* | Commande console d'import, API externe RAWG, panel admin, Voter, tests |

---

## 13. Découpage en étapes de développement

1. Setup base de données (Docker Postgres) + première migration.
2. Entité `User` + authentification (login / register / logout) + commande `app:create-admin`.
3. Entité `Game` + CRUD admin (saisie manuelle, sans API) → valide formulaires, Twig, sécurité par rôle.
4. `Genre` / `Platform` + `GameImportService` + commande `app:import-games` + téléchargement des couvertures.
5. `AnswerValidator`, `ScoreCalculator`, `RevealCalculator` **+ leurs tests unitaires** (services purs : à faire avant l'UI, c'est le cœur du jeu).
6. Entités `GameSession` / `Round` + `GameSessionManager` (tirage aléatoire) + `GameSessionVoter`.
7. Écran de jeu : grille, timer Stimulus, proxy d'image, soumission AJAX.
8. Écran de résultat + historique joueur + classement.
9. Panel admin complet (import via formulaire web) + statistiques.
10. Polish CSS, gestion des erreurs (RAWG indisponible, base sans jeu), cas limites (onglet fermé → manche `EnCours` clôturée au retour, partie abandonnée, purge des parties invité).

---

## 14. Décisions actées

- ✅ Réponse : champ texte libre, tolérance Levenshtein + candidats sur sous-titres + garde-fou numérique ([§2.2](#22-validation-de-la-réponse--champ-libre-avec-tolérance)). QCM = extension future.
- ✅ Grille **fixe 5×5 = 25 cases**, aucune notion de difficulté.
- ✅ Timing : 45 s par manche (1,8 s par case) + bouton "Je ne sais pas".
- ✅ Barème **linéaire** : `max(0, 1000 - 40 × revealedTiles)`, pas de bonus séparé.
- ✅ **Serveur autoritaire** : `Round.startedAt` en base, cases et score recalculés côté serveur, titre jamais envoyé avant la fin, image servie par un proxy à URL neutre.
- ✅ **Parties d'invités persistées** (`utilisateur = null`, rattachées à la session), exclues du classement et de l'historique, purgeables par commande.
- ✅ `Genre` / `Platform` : vraies entités Doctrine en ManyToMany avec `Game`.
- ✅ Priorité "aller plus loin" : panel admin + commande d'import RAWG.
- ✅ Stack figée : Symfony 8.1, PHP 8.4, PostgreSQL 16, AssetMapper (cf. [§10](#10-stack-technique-état-réel-du-projet)).

## 15. Points encore ouverts

- Ajouter ou non `symfony/ux-twig-component` (vs `{% include %}` partout) — [§9](#9-composants-twig--héritage).
- Durée de rétention des parties d'invités avant purge (proposition : 7 jours).
- Nombre de manches par partie : 5 (paramétrable via `services.yaml`) — à confirmer une fois le jeu jouable.

## LINTER
### PHP CS 
```bash
./vendor/bin/php-cs-fixer fix
./vendor/bin/php-cs-fixer check
```
### PHPSTAN
```bash
vendor/bin/phpstan analyse src tests
```

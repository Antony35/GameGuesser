# GameGuesser — Cahier des charges

> Le document de référence du projet : mécanique, modèle de données, décisions.
> Pour démarrer l'application, voir le [README](../README.md).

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
- L'ordre de révélation des cases est **calculé par le serveur** à partir de l'`id` de la manche (permutation déterministe, `RevealCalculator::revealOrder()`), et transmis au client en `data-*`. Le serveur ne raisonne toujours que sur le *nombre* de cases pour le score ; l'ordre est déterministe pour une raison de jeu, pas de score : tiré côté client, un simple F5 le redistribuerait jusqu'à découvrir la zone intéressante de la jaquette.
- Le joueur répond via un **champ texte libre** avec tolérance orthographique (voir [§2.2](#22-validation-de-la-réponse--champ-libre-avec-tolérance)).
- **Les essais sont illimités et une mauvaise réponse ne coûte rien** : seul le temps écoulé fait baisser le score. La manche reste ouverte jusqu'à la bonne réponse, l'abandon ou le délai.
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

**Étape 2 — Candidats acceptables.** Un titre à sous-titre doit pouvoir être trouvé par son sous-titre seul. Le titre en base est découpé sur `:`, `–`, `—`, et chaque segment normalisé (plus le titre complet) devient un **candidat** :

```
"The Legend of Zelda: Breath of the Wild"
  → candidats : "legend of zelda breath of the wild"
                "legend of zelda"
                "breath of the wild"      ← une saisie de ce segment est acceptée
```

Les segments de moins de 4 caractères après normalisation sont écartés (évite d'accepter `"II"` pour `"Portal II"`).

> **Le trait d'union simple `-` n'est pas un séparateur.** Dans les titres de jeux il relie presque toujours un mot composé (`Half-Life 2`) plutôt qu'il n'introduit un sous-titre. Découper dessus produirait le candidat `"half"` — 4 caractères, donc retenu — et une saisie `half` suffirait à valider la manche. Seuls `:` et les tirets longs `–` / `—` séparent.

**Étape 3 — Distance de Levenshtein** entre la saisie normalisée et chaque candidat, avec un **seuil proportionnel à la longueur du candidat** :

| Longueur du candidat | Fautes tolérées |
|---|---|
| ≤ 5 caractères | 0 (exact) |
| 6 à 10 caractères | 1 |
| 11 à 15 caractères | 2 |
| > 15 caractères | 3 |

**Garde-fou numérique** : la suite des chiffres de la saisie et celle du candidat doivent être **rigoureusement identiques**, sinon le candidat est rejeté avant même le calcul de distance. Sans cela, le seuil de 3 sur un titre long accepterait un opus pour un autre.

Cette règle est volontairement plus stricte que « les deux chaînes ne diffèrent que par des chiffres », qui laissait passer le cas mixte : `final fantasi 8` contre `final fantasy 7` comporte une faute de frappe **et** un chiffre différent, la règle ne s'appliquait donc pas, le seuil de 3 s'appliquait, la distance valait 2 — et FF8 était accepté pour FF7. Comme la conversion des chiffres romains a lieu avant, `final fantasy vii` et `final fantasy 7` restent équivalents.

Contrepartie assumée : un joueur qui ajoute un numéro à un titre qui n'en a pas (`dark souls 2` pour `Dark Souls`) est refusé. Le numéro d'opus fait partie de ce que le joueur doit savoir.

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

**Anti-spoiler de l'image** : les URLs RAWG contiennent le slug du jeu (`media.rawg.io/.../the-witcher-3.jpg`) — l'inspecteur du navigateur donnerait la réponse. L'image est donc servie par une **route proxy à URL neutre** : `GET /play/{session}/round/{number}/image`. À l'import, la couverture est téléchargée dans un répertoire **non public** (`var/covers/{slug}.{ext}`, l'extension suivant celle de l'URL RAWG) ; le proxy la renvoie en `BinaryFileResponse`.

**Une seule manche est atteignable à la fois** : `GET /play/{session}/round/{number}` redirige vers la manche en cours si le numéro demandé n'est pas le sien. Sans cette garde, revenir sur une manche close redonnerait 45 s de jaquette, et sauter en avant permettrait de démarrer les cinq manches en parallèle.

**Précision de l'horloge** : Doctrine mappe `datetime_immutable` sur `TIMESTAMP(0)`, sans microsecondes. `Round.startedAt` est donc volontairement calé sur la **seconde entière suivante** — sinon la valeur relue à la requête suivante différerait de celle qui a servi à rendre la page, d'un écart pouvant atteindre 1 s là où la grâce n'en tolère que 0,3. Arrondir vers le haut met la fraction restante du côté du joueur.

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

### `Platform`
- `id`, `name`, `rawgId` (unique, nullable)

> Les deux ManyToMany sont **unidirectionnelles**, portées par `Game` seul. Le côté inverse
> (`Genre::$games`) a existé jusqu'au lot 8 sans qu'aucun code ne le lise : il ne porte pas de
> colonne, le supprimer n'a donc rien changé au schéma.

### `GameSession` (une partie)
- `id`
- `user` (ManyToOne vers `User`, **nullable** — partie d'invité)
- `sessionId` (string, nullable — rattachement d'une partie d'invité, cf. `GameSessionVoter`)
- `totalScore` (int — somme des manches, figée à la clôture)
- `startedAt`, `endedAt` (nullable)
- `status` : **enum PHP** `GameSessionStatus { InProgress, Finished }` — le cas `Abandoned` est prévu mais **pas encore écrit** : rien ne l'affecte avant la purge des parties d'invités du lot 8. La colonne est un `VARCHAR` sans contrainte d'énumération côté SQL, l'ajouter ne demandera donc pas de migration.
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

### `User`
- `id`, `email` (unique — c'est l'identifiant de connexion), `password` (haché, nullable),
  `roles` (json), `nickname` (unique, 3 à 30 caractères — affiché au classement)
- Table **`app_user`** et non `user` : `user` est un mot réservé en PostgreSQL, et une table
  entre guillemets obligerait à les répéter dans chaque requête écrite à la main.
- `roles` ne stocke que les rôles **supplémentaires** : `ROLE_USER` est ajouté par
  `getRoles()` et jamais persisté, donc aucune ligne ne peut exister sans rôle.

> **Une partie a exactement un propriétaire.** `GameSession.user` et `GameSession.sessionId`
> s'excluent : une partie créée alors que le joueur est connecté porte `user` et **pas**
> `sessionId`, une partie d'invité l'inverse. L'invariant est tenu par le constructeur —
> il est privé, et les deux seules portes d'entrée sont `GameSession::forUser()` et
> `GameSession::forGuest()`. Le `GameSessionVoter` n'a plus qu'à lire celui qui est
> renseigné.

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
| `POST` | `/play/{session}/round/{number}/answer` | `app_play_answer` | `PLAY` | Soumission AJAX → JSON `{correct, statusLabel, score, roundOver, sessionOver, title?, sessionScore, nextUrl}` |
| `POST` | `/play/{session}/round/{number}/skip` | `app_play_skip` | `PLAY` | "Je ne sais pas" / timeout → JSON avec le titre |
| `GET` | `/play/{session}/result` | `app_play_result` | `PLAY` | Récap de la partie terminée |
| `GET` | `/leaderboard` | `app_leaderboard` | public | Classement |
| `GET`/`POST` | `/login`, `/register` | `app_login`, `app_register` | public | Authentification |
| `POST` | `/logout` | `app_logout` | `ROLE_USER` | Déconnexion |
| `GET` | `/profile` | `app_profile` | `ROLE_USER` | Historique des parties du joueur |
| `GET` | `/admin` | `app_admin_dashboard` | `ROLE_ADMIN` | Statistiques du catalogue et des parties |
| `GET` | `/admin/games` | `app_admin_game_index` | `ROLE_ADMIN` | Catalogue paginé, filtres genre / plateforme / titre |
| `GET`/`POST` | `/admin/games/new`, `/admin/games/{id}/edit` | `app_admin_game_new`, `_edit` | `ROLE_ADMIN` | Création et édition d'un jeu, jaquette comprise |
| `POST` | `/admin/games/{id}/delete` | `app_admin_game_delete` | `ROLE_ADMIN` | Suppression, refusée si le jeu a déjà été joué |
| `POST` | `/admin/games/{id}/cover/remove` | `app_admin_game_remove_cover` | `ROLE_ADMIN` | Retire la jaquette : le jeu sort du tirage sans perdre son historique |
| `GET` | `/admin/games/{id}/cover` | `app_admin_game_cover` | `ROLE_ADMIN` | Jaquette servie au panel (l'admin a le droit de voir la réponse) |
| `GET`/`POST` | `/admin/import` | `app_admin_import` | `ROLE_ADMIN` | Formulaire d'import RAWG (nombre de jeux, filtre genre/plateforme) |

**Une seule règle d'accès en `access_control`** : `^/admin` → `ROLE_ADMIN`. C'est le seul
endroit où un préfixe d'URL vaut mieux qu'un attribut par route — il couvre une section
entière, y compris le `/admin/import` que le lot 7 a écrit. Partout ailleurs, la protection
reste un `#[IsGranted]` posé à côté du `#[Route]`.

**Pourquoi `POST /play`** : créer une entité sur un `GET` est un effet de bord sur une méthode censée être sûre — et **Turbo Drive (installé) précharge les liens au survol**, ce qui remplirait la base de parties fantômes. Le bouton "Jouer" est donc un `<form method="post">`.

**Classement** : meilleur `totalScore` par utilisateur, parmi les sessions `Finished` avec `user IS NOT NULL`, top 20 — requête dédiée dans `GameSessionRepository` (DQL / QueryBuilder, pas de tri en PHP). C'est un `GROUP BY` : une ligne par joueur, quel que soit son nombre de parties. L'exclusion des invités est portée par le **`INNER JOIN` sur `s.user`** — une partie sans propriétaire n'a aucune ligne à joindre — et non par un `IS NOT NULL` qui répéterait ce que la jointure fait déjà.

Le classement lit `totalScore` et non la somme des manches : `GameSession::finish()` l'y a figée, et c'est précisément la raison d'être de la colonne (le profil, lui, affiche `currentScore()` puisqu'une partie peut y être encore en cours).

**Rang partagé en cas d'égalité** (1, 2, 2, 4) : calculé en PHP dans le repository, transporté par le DTO `LeaderboardEntry`. SQL le ferait avec `RANK() OVER (ORDER BY …)`, mais les *window functions* sont hors de portée de DQL et descendre en SQL natif pour quatre lignes de PHP est un mauvais échange. Un `loop.index` dans le template était exclu : il séparerait deux ex æquo sans raison lisible.

**Ligne « et toi ? »** : un joueur connecté absent du top 20 voit son propre rang en pied de tableau — `COUNT` des joueurs strictement au-dessus, +1. Un joueur qui n'a jamais terminé de partie n'est pas classé dernier : il n'est pas classé du tout, et lit un message.

---

## 6. Services métier (logique isolée, hors contrôleurs)

- **`RawgClient`** : tout ce que le projet sait dire à RAWG, et rien d'autre. Il parle HTTP et rend des tableaux ; il ne touche ni Doctrine ni la notion de jeu. C'est cette séparation qui rend l'import testable contre un `MockHttpClient` sans base, et le mapping testable sans réseau.
- **`GameImportService`** : mappe le JSON vers `Game` / `Genre` / `Platform`, télécharge la couverture dans `var/covers/`, déduplique par `rawgId` puis par `slug`, écarte les jeux sans image, **valide chaque `Game` avant de le persister** (un seul titre trop long ferait autrement échouer le `flush` final et perdrait tous les autres), puis flushe une fois. Utilisé **à l'identique** par la commande console et par le contrôleur admin. Retourne un DTO `ImportResult { created, duplicates, rejected, errors }` — trois issues plutôt qu'un `skipped` unique, parce que « tu avais déjà ces 38 jeux » et « 6 étaient inexploitables » n'appellent pas la même réaction.
- **`GameRules`** : les cinq nombres qui définissent le jeu (durée, cases, grâce, score de base, manches par partie), lus une seule fois depuis les `parameters` et validés une seule fois. Tous les services ci-dessous le reçoivent au lieu de réinjecter les paramètres un par un.
- **`AnswerValidator`** : normalisation + candidats + Levenshtein ([§2.2](#22-validation-de-la-réponse--champ-libre-avec-tolérance)). Sans dépendance externe.
- **`ScoreCalculator`** : score d'une manche à partir du nombre de cases révélées ([§2.3](#23-scoring)).
- **`RevealCalculator`** : convertit un temps écoulé en nombre de cases révélées (`floor`, grâce de 300 ms, plafond 25) — c'est la pièce anti-triche, isolée pour être testée. Il ne lit jamais l'horloge : l'instant lui est toujours passé en argument.
- **`GameSessionManager`** : orchestration — tirage aléatoire de 5 jeux distincts (`ORDER BY RANDOM()` côté SQL, exclusion des jeux sans image), création des manches numérotées, enregistrement d'une réponse, calcul du score total, transitions de statut, clôture des manches restées `InProgress` au-delà du délai. C'est **le seul point du projet qui lit l'heure**, via `ClockInterface` injectée : les tests substituent un `MockClock` et décrivent le temps écoulé au lieu de l'attendre.

*(L'ancien `ImageGridService` est supprimé : il servait à faire varier la grille "selon la difficulté", ce qui contredit la décision d'une grille fixe 5×5. Aucune notion de difficulté n'existe dans le projet.)*

---

## 7. Intégration API RAWG + commande Symfony

- Commande : `symfony console app:import-games --limit=50 --genre=action --platform=nintendo-switch`
  - construit un `RawgImportInput` et le passe à `GameImportService` ;
  - barre de progression (`ProgressBar`), démarrée au premier jeu reçu pour qu'un filtre
    invalide n'affiche pas une barre pleine au-dessus de son erreur ;
  - récapitule importés / déjà connus / écartés, plus le total de jeux jouables.
- **Le client HTTP est un `scoped_client`**, déclaré dans `framework.yaml` : `base_uri`,
  `timeout`, `retry_failed` et surtout `query: { key: '%env(RAWG_API_KEY)%' }`. La clé
  voyage donc sur chaque requête sans qu'une seule concaténation existe en PHP —
  `RawgClient` ne voit jamais le secret. L'injection se fait par le **nom du paramètre**
  (`HttpClientInterface $rawgClient` ↔ client `rawg.client`).
- **Pagination obligatoire** : RAWG plafonne `page_size` à **40** et le fait *silencieusement*
  (`page_size=100` répond 200 avec 40 résultats). `--limit=50` implique donc 2 requêtes. La
  boucle vit dans le service, la commande ne compte pas les pages. Le `page_size` reste
  constant d'une page à l'autre : RAWG pagine par offset, donc rétrécir la dernière page
  décalerait tout ce qui suit.
- **`--limit` compte les jeux créés, pas les résultats parcourus**, et la boucle est bornée par
  `GameImportService::MAX_PAGES` (10, soit 400 résultats au plus). Un jeu déjà connu ne
  consomme donc plus le quota : la boucle passe à la page suivante jusqu'à en avoir assez.
  Compter les résultats examinés rendait l'import stérile dès que le catalogue contenait les
  premières pages de RAWG — l'ordre (`-added`) est stable et chaque exécution repart de la
  page 1, si bien que le panel web, plafonné à 40, ne pouvait plus rien importer passé 40
  jeux. Le plafond de pages est ce qui paie la règle : sans lui, une commande réclamant des
  jeux que RAWG n'a plus paginerait jusqu'au bout de l'API.
- **Panel admin web** : `/admin/import` (`RawgImportType`) construit le *même*
  `RawgImportInput` et lit le *même* `ImportResult`. Aucune règle d'import n'existe deux
  fois. Seule différence, portée par un **groupe de validation** `web` : 40 jeux maximum par
  import depuis le navigateur, la commande n'ayant pas cette limite.
- **Filtres validés avant le premier appel.** RAWG répond à un filtre inconnu par un `200 OK`
  avec `count: 0` — et `platforms` n'accepte que des **ids**, si bien que `platforms=pc`
  (un slug pourtant plausible) importe zéro jeu sans rien signaler. Les listes `/genres` et
  `/platforms` sont donc lues une fois, mises en cache une semaine (`CacheInterface`), et un
  slug absent lève une `UnknownRawgFilterException` qui affiche les valeurs acceptées.
- Le plan gratuit de RAWG **exige une attribution** : lien vers RAWG dans le footer.
- Les échecs réseau sont traduits en une exception de domaine unique
  (`RawgUnavailableException`) : timeout, 401 clé invalide, 429 quota. Le statut est lu
  avant `toArray(false)` — sans quoi une `ClientException` recopierait l'URL, **clé API
  comprise**, dans les logs. Message remonté à l'admin, log Monolog.

**Ce que l'import fait d'un jeu qu'il connaît déjà** : il le complète, il ne le réécrit
jamais. Un jeu est retrouvé par `rawgId`, à défaut par `slug` — cette seconde branche est ce
qui permet à un jeu saisi à la main d'être **adopté** (il gagne son `rawgId`) au lieu de
percuter l'index unique. Ensuite, seuls les trous sont comblés (`??=`) : année manquante,
jaquette manquante, collections vides. Un titre corrigé dans le panel survit à tous les
imports suivants — c'est la contrepartie de la décision du lot 6 de garder l'édition
complète. Les genres et plateformes suivent la même règle d'adoption, par `rawgId` puis par
nom, sans quoi un second « Action » violerait `uniq_genre_name`.

---

## 8. Assets (JS / CSS)

- **CSS** : grille de révélation (CSS `grid` + overlay par case), barre de progression du timer, thème du jeu. CSS maison dans `assets/styles/`, importé par `assets/app.css`.
- **JS** (Stimulus, déjà intégré via AssetMapper + StimulusBundle) :
  - `reveal_controller.js` : timer, révélation progressive, appel `fetch` de la réponse, mise à jour du score renvoyé par le serveur ;
  - `catalog_filter_controller.js` (lot 6) : soumet le formulaire de filtres 300 ms après la dernière frappe. Il **ne filtre rien lui-même** — voir [§14](#14-décisions-actées) ;
  - `view_mode_controller.js` (lot 6) : bascule grille / liste dense du catalogue admin, mémorisée en `localStorage` ;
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
  - *Twig Components* (`symfony/ux-twig-component`, **installé au lot 5**) pour les composants porteurs de logique : `ScoreBadge`, `RevealGrid`, `GameCard` ;
  - simples `{% include %}` pour les fragments statiques : `_nav.html.twig`, `_footer.html.twig`, `_flash_messages.html.twig`.

**Pourquoi un composant plutôt qu'un `{% include %}`** : un Twig Component est une **classe**, donc il reçoit des services par autowiring. `ScoreBadge` injecte `ScoreCalculator` et calcule lui-même le score maximal d'une partie ; avant lui, `PlayController::result()` et `ProfileController` passaient tous deux un `max_score` au template et le classement en aurait fait un troisième — trois occasions de diverger sur ce que vaut une partie parfaite. `RevealGrid` lit de la même façon le nombre de cases dans `GameRules` : aucun template n'écrit plus « 25 ».

`GameCard` est né au lot 6, avec son premier appelant : le catalogue admin est la seule page du projet qui affiche des jeux pour eux-mêmes. Ce qui en fait une classe plutôt qu'un `{% include %}` est `$deletable` — savoir si un jeu peut être supprimé est une règle, pas du balisage, et `AdminGameController::delete()` applique la même. Il n'injecte aucun service, contrairement à `ScoreBadge` : le nombre de manches jouées lui est passé par la liste, qui l'a compté **une fois pour toute la page**. Un composant qui interrogerait la base lui-même mettrait une requête derrière chaque carte.

**Où vit le CSS d'un composant** : dans `assets/styles/components.css`, importée par `app.css` — donc chargée partout. `ScoreBadge` s'affiche sur trois pages qui chargent trois feuilles différentes (`game.css`, `auth.css`, `leaderboard.css`) : son style ne peut pas dépendre de celle qui est présente. Seul le *placement* du composant dans une mise en page reste dans la feuille de la page.

La règle vaut pour **tout balisage rendu par plus d'une page**, composant ou non : `.pagination`, écrite dans `auth.css` pour l'historique du profil, n'a rien stylé du jour où le catalogue admin a repris le même `<nav>` — cette page charge `admin.css`. `RevealGrid` a suivi le même chemin : son overlay (`.cover__grid`, `.tile`) vit désormais dans `components.css`, tandis que `.cover` — la scène positionnée contre laquelle il s'aligne — reste dans `game.css`. C'est la frontière : le composant apporte son apparence, la page fournit la boîte.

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

- **Unitaires** (sans base) : `AnswerValidator` (accents, articles, sous-titres, chiffres romains, garde-fou numérique, seuils limites), `ScoreCalculator` (0 / 25 cases / bornes), `RevealCalculator` (grâce, plafond), `GameRules` (invariants refusés au démarrage), les transitions de `Round` et `GameSession`, et `GameSessionManager` sur `MockClock` (réponse juste, réponse fausse, hors délai, abandon vs timeout, manche déjà close, clôture au retour sur l'onglet).
- **Fonctionnels** (`WebTestCase`) : **aucun titre de jeu dans le HTML d'une manche en cours** et **403 pour un visiteur qui n'est pas propriétaire de la partie** — les deux règles structurantes du projet, vérifiées plutôt que supposées. Le lot 4 y ajoute les **deux branches du `GameSessionVoter`** (la partie d'un joueur connecté est en 403 pour un autre joueur, comme celle d'un invité l'est pour un autre invité), le parcours inscription → connexion automatique, le mot de passe qui n'atteint jamais la base en clair, `/profile` privé, et l'historique qui ignore les parties d'invité jouées depuis le même navigateur. Le lot 5 y ajoute le classement — l'ordre par meilleure partie, les invités exclus, les parties en cours exclues, les ex æquo à rang partagé, la ligne du joueur hors top 20 — parce que tout s'y joue dans le SQL : simuler le repository ne testerait que le template. Un test verrouille aussi la taille de la grille rendue par `RevealGrid`, plus aucun template ne portant le nombre 25, et un autre le proxy de jaquette : nom de fichier neutre et `Cache-Control: private`. Le lot 6 ajoute le panel : les cinq routes `/admin/*` refusées d'un bloc à un `ROLE_USER` (403) et un visiteur renvoyé au formulaire de connexion, la suppression refusée sur un jeu déjà joué **et vérifiée côté serveur** malgré le bouton absent de la carte, le doublon de titre arrêté par `UniqueEntity` plutôt que par l'index PostgreSQL, l'upload qui atterrit vraiment dans `var/covers/` sous le nom du slug et l'extension réelle du fichier, et le filtre par genre qui **n'ampute pas** les tags affichés — le piège du `WHERE` sur une jointure sélectionnée, que `MEMBER OF` évite.

Ces tests-là écrivent de vrais fichiers : la transaction annule les lignes, pas les fichiers, donc `tearDown()` les supprime. Ils relisent aussi la base après un POST (`clear()` puis `find()`) : le client réinitialise les services entre deux requêtes, l'`EntityManager` compris, si bien que l'instance gardée par le test est détachée et porte encore les valeurs d'avant.

L'isolation par transaction, le catalogue de test et le démarrage d'une partie vivent dans `tests/DatabaseTestCase.php`, dont héritent les trois classes fonctionnelles — elles en portaient trois copies.

Les tests fonctionnels ont besoin de la base de test et des identifiants du conteneur Docker. Ils se lancent donc **par la CLI Symfony**, comme les commandes console :

```bash
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction
symfony php vendor/bin/phpunit
```

`.env.local` n'est volontairement pas chargé en environnement `test` (Symfony garantit ainsi des tests reproductibles) : `vendor/bin/phpunit` seul retomberait sur les identifiants d'exemple de `.env`. Aucune base n'est polluée pour autant — chaque test fonctionnel ouvre une transaction et la rejoue à l'envers.

---

## 12. Couverture des contraintes du projet

| Contrainte | Où c'est couvert |
|---|---|
| App web retournant du HTML | Twig, toutes les routes de [§5](#5-pages--routes) |
| Au moins deux ressources exposées | `Game` (CRUD admin) et `GameSession` (create / read / update) — [§4](#4-modèle-de-données) |
| Au moins un traitement de formulaire | Formulaires Symfony **avec validation et CSRF** : `RegistrationFormType`, `GameFormType` (upload compris), `RawgImportType` — [§5](#5-pages--routes), [§7](#7-intégration-api-rawg--commande-symfony) |
| Assets (JS, CSS) | AssetMapper + Stimulus + CSS maison — [§8](#8-assets-js--css) |
| BDD relationnelle, ORM, Entity, Doctrine, migrations | PostgreSQL 16, 6 entités dont 2 ManyToMany, migrations versionnées — [§4](#4-modèle-de-données), [§10](#10-stack-technique-état-réel-du-projet) |
| Composants Twig et héritage | `base.html.twig` + héritage à 2 niveaux + Twig Components `ScoreBadge` / `RevealGrid` — [§9](#9-composants-twig--héritage) |
| Authentification | `security-bundle`, `form_login`, 3 rôles, `GameSessionVoter` — [§3](#3-rôles-utilisateurs--authentification), [§2.4](#24-modèle-dexécution-serveur-autoritaire) |
| Services | 5 services métier injectés, aucune logique dans les contrôleurs — [§6](#6-services-métier-logique-isolée-hors-contrôleurs) |
| *Aller plus loin* | Commande console d'import, API externe RAWG, panel admin, Voter, tests |

---

## 13. Lots livrés

L'ordre réellement suivi, qui diffère du découpage envisagé au départ : le cœur métier a été
écrit et testé **avant** l'interface, et l'authentification n'est venue qu'une fois le jeu
jouable en invité.

| Lot | Contenu |
|---|---|
| 0 | Socle web : layout, partials, CSS, AssetMapper |
| 1 | Catalogue : `Game` / `Genre` / `Platform`, `CoverStorage`, `CoverDownloader` |
| 2 | Cœur métier pur : `ScoreCalculator`, `RevealCalculator`, `AnswerValidator` + tests unitaires |
| 3 | MVP jouable en invité : `GameSession` / `Round`, `GameSessionManager`, `GameSessionVoter`, écran de jeu |
| 4 | Authentification : `User`, `security.yaml`, inscription, profil, `app:create-admin` |
| 5 | Classement + Twig Components (`ScoreBadge`, `RevealGrid`), passage général à `#[Template]` |
| 6 | Panel admin : tableau de bord, CRUD du catalogue, filtres, `GameCard` |
| 7 | Import RAWG : `RawgClient`, `GameImportService`, `app:import-games`, `/admin/import` |
| 8 | Audit de mise en production : code mort, duplication, sécurité, purge des commentaires |

Reste envisagé : purge des parties d'invités (`GameSessionStatus::Abandoned`), formulaire de
contact, `object-fit` sur le récap.

---

## 14. Décisions actées

- ✅ Réponse : champ texte libre, tolérance Levenshtein + candidats sur sous-titres + garde-fou numérique ([§2.2](#22-validation-de-la-réponse--champ-libre-avec-tolérance)). QCM = extension future.
- ✅ Grille **fixe 5×5 = 25 cases**, aucune notion de difficulté.
- ✅ Timing : 45 s par manche (1,8 s par case) + bouton "Je ne sais pas".
- ✅ Barème **linéaire** : `max(0, 1000 - 40 × revealedTiles)`, pas de bonus séparé.
- ✅ **Serveur autoritaire** : `Round.startedAt` en base, cases et score recalculés côté serveur, titre jamais envoyé avant la fin, image servie par un proxy à URL neutre.
- ✅ **Parties d'invités persistées** (`utilisateur = null`, rattachées à la session), exclues du classement et de l'historique, purgeables par commande.
- ✅ **Aucun rattachement rétroactif des parties d'invité au moment de la connexion.** Une partie jouée sans compte le reste : elle n'entre ni dans l'historique ni dans le classement, même si le joueur s'inscrit dans la minute. Rattacher ouvrirait la porte à jouer dix parties en invité pour ne garder que la meilleure au moment de créer le compte.
- ✅ **On se connecte avec son adresse e-mail**, le pseudo ne sert qu'à l'affichage. Un provider Doctrine sur `email` suffit, là où « e-mail ou pseudo » demanderait un `UserLoaderInterface` et l'interdiction qu'un pseudo ressemble à l'e-mail d'un autre.
- ✅ **`remember_me` en mode *signature-based*** : rien n'est stocké côté serveur, le cookie est signé avec le mot de passe haché — le changer invalide toutes les sessions persistantes d'un coup.
- ✅ **Le formulaire d'inscription se lie à un DTO (`RegistrationInput`), pas à `User`.** Le mot de passe en clair ne touche jamais l'entité, donc il ne peut pas être persisté par accident ; et `User` garde un constructeur qui exige un e-mail et un pseudo, ce qu'un `data_class` interdirait (le composant Form instancie sans arguments).
- ✅ **Le rôle admin ne s'obtient pas depuis le web** : `app:create-admin` le donne depuis un shell, à quelqu'un qui a déjà accès au serveur. Le mot de passe est demandé sur un prompt masqué pour ne pas atterrir dans l'historique.
- ✅ **Ordre de révélation déterministe côté serveur**, dérivé de l'id de la manche : stable au rechargement, différent d'une manche à l'autre ([§2.1](#21-révélation-de-limage)).
- ✅ **Essais illimités sans pénalité** : le temps est la seule monnaie du score.
- ✅ **Écran intermédiaire entre deux manches** : le titre, la jaquette complète et le score s'affichent, le joueur passe à la suite par un bouton — c'est là qu'on apprend les jeux qu'on ne connaissait pas.
- ✅ **Un seul endpoint pour l'abandon et le délai** (`POST …/skip`) : le serveur compare le temps écoulé à la durée de la manche pour trancher entre `Skipped` et `Failed`, le client ne le déclare pas.
- ✅ **Une seule source pour les règles du jeu** : `GameRules` porte les cinq nombres et leurs invariants ; les services et contrôleurs le reçoivent au lieu de réinjecter les `parameters` chacun de leur côté. Une règle ne se recalcule jamais dans un template.
- ✅ **Les contrôleurs ne rendent pas, ils retournent des données.** Le template est déclaré par `#[Template]` à côté de `#[Route]`, l'action retourne un `array` — plus aucun `$this->render()` dans le projet. Le listener de Twig Bridge conserve tout ce que faisait `AbstractController::render()` : il appelle `createView()` sur les formulaires et répond **422** quand l'un d'eux est soumis invalide. Une action qui redirige garde le type `array|Response` : dès qu'elle rend une `Response`, le listener s'efface.
- ✅ **Ex æquo au classement : rang partagé** (1, 2, 2, 4), calculé dans le repository, jamais un `loop.index` de template.
- ✅ **Le classement affiche son rang au joueur connecté hors du top 20**, et distingue « pas encore classé » de « classé dernier ».
- ✅ **Un Twig Component n'est créé que s'il a un appelant** : `ScoreBadge` et `RevealGrid` au lot 5, `GameCard` seulement quand le CRUD admin listera des jeux.
- ✅ **Les valeurs dérivées d'une entité sont des propriétés virtuelles PHP 8.4**, pas des getters : `GameSession::$currentScore`, `$foundCount`, `$currentRound` et `Game::$playable` s'écrivent `{ get => … }`. Sans attribut ORM, Doctrine les ignore — aucune colonne, aucune valeur à tenir synchronisée. Les templates ne changent pas : Twig résout `session.currentScore` de la même façon. Une méthode reste une méthode dès qu'elle prend un argument (`GameSession::round(int)`).
- ✅ **Le JSON d'une manche ne transporte que ce que le navigateur lit.** Le statut brut et le nombre de cases y voyageaient sans être affichés : l'entité les garde, le client compte ses propres cases.
- ✅ **`#[Cache]` porte la fraîcheur du proxy d'image, pas sa visibilité.** `BinaryFileResponse` se déclare `public` dans son propre constructeur, et l'attribut n'écrase jamais une directive déjà posée : le `public: false` est donc passé au constructeur. Un test fonctionnel verrouille `private, max-age=3600` — sans lui, la bascule vers l'attribut aurait rendu les jaquettes publiquement cachables sans que rien ne le signale.
- ✅ **Le temps est une dépendance, pas un effet de bord** : `GameSessionManager` reçoit `ClockInterface`, `RevealCalculator` et les entités reçoivent l'instant en argument. Personne n'appelle `new \DateTimeImmutable()` en cachette, donc tout est testable à la seconde près.
- ✅ **Entités `final`** : Doctrine 3.6 sur PHP 8.4 utilise les *lazy objects* natifs, il n'y a plus de proxy généré à hériter.
- ✅ **Un jeu déjà joué ne se supprime pas.** Ses manches portent l'historique de parties
  terminées : les effacer fausserait des scores figés, et un `ON DELETE SET NULL` viderait
  les récaps de leur jaquette et de leur titre. Le panel propose à la place de **retirer la
  jaquette** — `Game::$playable` devient faux, `pickRandom()` l'ignore, rien n'est perdu.
  La suppression franche reste ouverte pour un jeu que personne n'a joué. La carte masque
  le bouton, mais c'est `AdminGameController::delete()` qui décide : un POST fabriqué à la
  main ne doit pas emporter cinq manches.
- ✅ **Le slug est dérivé du titre à la création, puis figé.** C'est l'identité du jeu ; le
  titre n'en est que l'étiquette. Le recalculer à chaque édition renommerait le fichier de
  jaquette (`{slug}.{ext}`) à chaque correction de typo. Les jeux importés, eux, reprennent
  le slug que RAWG leur donne — voir la décision du lot 7 plus bas.
- ✅ **Le formulaire de jeu se lie à l'entité, pas à un DTO.** `RegistrationInput` existait
  pour empêcher le mot de passe en clair d'atteindre `User` ; aucun champ n'est dangereux
  ici, et le seul non mappé est l'upload. `Game` gardant un constructeur exigeant, c'est
  `empty_data` qui le construit — la porte documentée du composant Form, et l'endroit où le
  slug est dérivé. `UniqueEntity` s'applique alors sur le slug, avec un `error_mapping` qui
  ramène la violation sous le champ Titre, le seul que l'admin voit.
- ✅ **Les deux collections du formulaire passent par `by_reference: false`.** Sans lui,
  PropertyAccess tente d'assigner `Game::$genres`, une propriété `private(set)`, et la
  requête meurt. Désactivé, il cherche la paire `addGenre()` / `removeGenre()` et applique
  la différence — ce qui est aussi la façon de dire à Doctrine ce qui a changé plutôt que de
  lui tendre une collection neuve.
- ✅ **Les filtres du catalogue s'écrivent en `MEMBER OF`, pas en condition sur la
  jointure.** Les deux ManyToMany sont jointes *et sélectionnées* pour que douze cartes ne
  déclenchent pas vingt-quatre requêtes ; un `WHERE genre.id = :id` sur cet alias
  n'hydraterait la collection qu'avec le genre filtré, et la carte affirmerait que le jeu
  n'en a pas d'autre. La sous-requête ne touche pas à ce qui est chargé.
- ✅ **Le filtre du catalogue est instantané à l'écran, mais reste calculé par le serveur.**
  `catalog_filter_controller.js` soumet le formulaire GET 300 ms après la dernière frappe ;
  Turbo Drive remplace le contenu sans rechargement, donc l'effet est celui d'un filtrage
  local. Filtrer réellement dans le navigateur aurait été un piège : il n'aurait vu que les
  douze jeux de la page affichée et annoncé « aucun résultat » pour un jeu présent en
  page 2 — insoutenable dès que l'import RAWG remplira le catalogue. Le bouton « Filtrer »
  reste dans le HTML : sans JavaScript, c'est lui qui fait le travail.
- ✅ **Le mode d'affichage, lui, ne concerne pas le serveur.** Grille ou liste dense est une
  classe posée sur le conteneur par `view_mode_controller.js` et retenue en `localStorage` :
  ni paramètre d'URL, ni cookie, ni requête. `GameCard` rend exactement le même balisage
  dans les deux cas — un composant qui saurait comment on le dispose n'en serait plus un.
- ✅ **L'admin voit les jaquettes par une route à lui** (`/admin/games/{id}/cover`).
  `app_play_image` est indexée sur une manche et gardée par le `GameSessionVoter` ; ici le
  pare-feu a déjà établi qui demande, et un admin a le droit de voir la réponse. Pas de
  `#[Cache]` dessus, contrairement au proxy de jeu : une jaquette qu'on vient de remplacer
  doit apparaître tout de suite.
- ✅ **Le tableau de bord ne compte pas les comptes inscrits.** Le faire demanderait un
  `UserRepository` dont l'unique méthode déléguerait à `count([])`, et le projet ne crée pas
  de repository sans requête propre. Il affiche à la place les joueurs qui ont terminé une
  partie — le nombre qui dit si le jeu est joué.
- ✅ **Un jeu importé garde le slug que RAWG lui donne.** Le Slugger reste la règle pour un
  jeu saisi à la main, mais RAWG garantit l'unicité des siens et distingue `hitman` (2000)
  de `hitman-2016` — deux homonymes re-slugués depuis leur titre se percuteraient sur
  `uniq_game_slug`. Bénéfice inattendu et vérifié : les 25 jeux du catalogue manuel
  portaient déjà les slugs de RAWG, donc le premier import les a **reconnus et adoptés** au
  lieu de les dupliquer.
- ✅ **Un import comble les trous, il n'écrase jamais.** Année, jaquette ou collections
  absentes sont complétées ; un titre corrigé dans le panel ne bouge plus. C'est le pendant
  de la décision du lot 6 de garder l'édition admin complète *parce que* RAWG produit des
  données à corriger — écraser annulerait ces corrections à chaque import. Les collections
  ne sont remplies que si elles sont vides : y ajouter ferait revenir un genre qu'un admin
  a délibérément retiré.
- ✅ **Les filtres d'import sont validés contre les référentiels RAWG avant le premier
  appel.** RAWG répond `200 OK / count: 0` à un filtre inconnu, et `platforms` n'accepte que
  des ids : `platforms=pc` n'importe rien et ne dit rien. Les listes `/genres` et
  `/platforms` sont donc lues une fois et mises en cache une semaine — ce qui permet
  d'écrire `--platform=nintendo-switch` plutôt que `--platform=7`, et de répondre à une
  faute de frappe par la liste des valeurs acceptées.
- ✅ **Le plafond de l'import web est une contrainte de groupe, pas un second DTO.**
  `RawgImportInput` porte `#[Assert\LessThanOrEqual(40, groups: ['web'])]` ; le formulaire
  valide `['Default', 'web']`, la commande `Default` seul. Une classe de plus aurait dupliqué
  les trois champs pour n'en contraindre qu'un.
- ✅ **La clé RAWG est portée par un `scoped_client`, pas par le service.** `query: { key: … }`
  dans `framework.yaml` la place sur chaque requête sortante ; aucune ligne de PHP ne
  concatène le secret, et la lecture du statut avant `toArray()` l'empêche d'atterrir dans
  un message d'exception.
- ✅ **Le catalogue manuel a été supprimé.** `app:seed-games` et `data/games.php` remplissaient
  la base en attendant que RAWG revienne ; l'import et le CRUD admin couvrent les deux cas,
  et le projet ne garde pas de code que rien n'appelle. Les tests n'en dépendaient pas :
  `DatabaseTestCase::seedGames()` construit ses propres entités. Contrepartie assumée : la
  mise en route d'une installation neuve passe désormais par RAWG ou par la saisie manuelle
  dans le panel.
- ✅ `Genre` / `Platform` : vraies entités Doctrine en ManyToMany avec `Game`.
- ✅ Priorité "aller plus loin" : panel admin + commande d'import RAWG.
- ✅ Stack figée : Symfony 8.1, PHP 8.4, PostgreSQL 16, AssetMapper (cf. [§10](#10-stack-technique-état-réel-du-projet)).

## 15. Points encore ouverts

- Durée de rétention des parties d'invités avant purge (proposition : 7 jours).
- Nombre de manches par partie : 5 (paramétrable via `services.yaml`) — à confirmer une fois le jeu jouable.
- Les contrôles d'accès du jeu gardent `statusCode: 403` ; `/profile` ne le met pas, et c'est voulu : un visiteur qui arrive là **manque** vraiment d'une connexion, la redirection vers le formulaire est la bonne réponse.
- **L'import web est synchrone**, d'où le plafond de 40. Le passer en `Messenger` le rendrait
  asynchrone et lèverait la limite, mais demanderait un transport, un worker et un écran de
  suivi — hors du périmètre d'un projet d'apprentissage dont la commande console couvre déjà
  les gros volumes.
- **Deux formats de jaquettes coexistent.** RAWG expose `background_image`, un artwork
  paysage, quand le catalogue manuel utilisait des jaquettes Steam 600×900. La grille 5×5
  étant carrée, le jeu n'en souffre pas ; l'écran de fin de manche, lui, affiche des images
  de proportions différentes. Corrigeable au lot 9 par un `object-fit` sur le récap.

---

## 16. Sécurité

Les mesures en place, et pourquoi chacune existe.

| Mesure | Contre quoi |
|---|---|
| `GameSessionVoter` (attribut `PLAY`) | IDOR : changer `{session}` dans l'URL donnerait la partie d'autrui |
| Proxy d'image à URL neutre, `var/covers/` hors de `public/` | Le nom de fichier porte le slug, donc la réponse |
| Aucune entité `Game` dans le scope d'un template de jeu | Fuite du titre dans le HTML, structurellement impossible |
| `login_throttling` (5 essais/min) | Force brute sur le formulaire de connexion |
| `#[Assert\NotCompromisedPassword]` | Mot de passe déjà présent dans une fuite connue (k-anonymity, le mot de passe ne sort jamais) |
| `remember_me` *signature-based* sur `password` | Un changement de mot de passe invalide tous les cookies d'un coup |
| CSRF *stateless* sur tous les POST | Requêtes forgées depuis un autre site |
| `JsonAwareEntryPoint` | Un `fetch()` refusé recevait une redirection HTML qu'il parsait en JSON |
| `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` | Sniffing MIME, clickjacking, fuite d'URL de partie vers RAWG |
| Limite de 5 Mo **en streaming** dans `CoverDownloader` | Une URL répondant 200 sans jamais s'arrêter |
| Clé RAWG portée par le `scoped_client`, statut lu avant `toArray()` | La clé dans un message d'exception, donc dans les logs |
| Pages d'erreur 403 / 404 / 500 | La page Symfony par défaut en production |
| `#[\SensitiveParameter]` sur les mots de passe | Le mot de passe en clair dans une trace d'exception |

**Pas de Content-Security-Policy pour l'instant.** AssetMapper sert des modules ES et une
`importmap` ; une politique assez stricte pour valoir la peine demanderait un nonce sur chaque
script inline. À écrire proprement plutôt qu'à improviser.

---

## 17. Qualité

```bash
symfony php vendor/bin/phpunit            # 181 tests
vendor/bin/phpstan analyse --no-progress  # level 6
vendor/bin/php-cs-fixer check             # @Symfony
```

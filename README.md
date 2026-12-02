# 🎮 GameGuesser

**Devine le jeu vidéo avant que sa jaquette ne se dévoile.**

Une image masquée par 25 cases. Elles tombent une à une, à raison d'une toutes les 1,8
seconde. Plus tu réponds tôt, plus tu marques — et à la vingt-cinquième case, l'image est
entière et la manche ne vaut plus rien. Cinq manches par partie, un classement à la fin.

Projet d'apprentissage Symfony 8.2 / PHP 8.4, dont l'architecture est l'objet autant que le
jeu lui-même.

![img.png](docs/screenshot.png)
---

## Démarrer

Il faut Docker, PHP 8.4, la [CLI Symfony](https://symfony.com/download) et une clé API
[RAWG](https://rawg.io/apidocs) (gratuite).

```bash
composer install

echo 'RAWG_API_KEY=ta_clé' >> .env.local     # non versionné, c'est voulu
docker compose up -d database

symfony console doctrine:database:create
symfony console doctrine:migrations:migrate --no-interaction
symfony console app:import-games --limit=40  # remplit le catalogue depuis RAWG
symfony console app:create-admin ton@email.fr TonPseudo

symfony server:start -d
```

Et c'est jouable sur <http://127.0.0.1:8000>. Sans compte : la partie est bien jouée et
scorée côté serveur, elle n'entre simplement ni dans l'historique ni dans le classement.

> **Toujours `symfony console`, jamais `php bin/console`** : seule la CLI Symfony injecte le
> `DATABASE_URL` du conteneur Docker.

---

## Comment ça marche

Un seul concept à comprendre, et tout le reste en découle : **le serveur est l'autorité**.

Le minuteur JavaScript n'est qu'un affichage. Le navigateur ne dit jamais combien de cases
sont tombées ni combien de points valent la manche — le serveur les recalcule à chaque
requête depuis `Round.startedAt`, l'unique instant qu'il a écrit lui-même.

```
      navigateur                          serveur
      ──────────                          ───────
  GET /play/1/round/1  ───────────────►   Round.startedAt = now()   (idempotent)
                       ◄───────────────   HTML : cases, ordre, secondes restantes
                                          ...mais jamais le titre

  [le joueur tape]
  POST .../answer      ───────────────►   elapsed  = now() - startedAt
                                          revealed = f(elapsed)
                                          AnswerValidator + ScoreCalculator
                       ◄───────────────   JSON { correct, score, title? }
                                                            └─ seulement si la manche est close
```

Trois conséquences qui expliquent la moitié du code :

- **Le titre ne quitte pas le serveur avant la fin de la manche.** Pas dans le HTML, pas dans
  une URL, pas dans un `data-*`. `PlayController::round()` ne passe au template que des
  scalaires — aucune entité `Game` n'y entre, donc la fuite est structurellement impossible.
- **Les jaquettes vivent hors de `public/`**, dans `var/covers/`. Leur nom de fichier est le
  slug du jeu : les servir directement mettrait la réponse dans l'onglet réseau. Une route
  proxy les renvoie sous le nom neutre `cover.jpg`.
- **Rafraîchir ne rebat pas les cartes.** L'ordre de chute des cases est dérivé de l'id de la
  manche, donc stable : impossible de marteler F5 jusqu'à ce que la zone intéressante sorte.

---

## Architecture

```
src/
├── Config/GameRules.php        Les 5 nombres du jeu (durée, cases, score…), lus une fois
│                               depuis services.yaml et validés une fois
├── Entity/                     6 entités. Propriétés publiques, propriétés virtuelles
│                               PHP 8.4 pour les valeurs dérivées, aucun getter trivial
├── Service/
│   ├── AnswerValidator.php     Tolérance orthographique : normalisation, sous-titres,
│   │                           chiffres romains, Levenshtein pondéré. Zéro dépendance
│   ├── ScoreCalculator.php     Barème linéaire
│   ├── RevealCalculator.php    Temps écoulé → cases révélées. La pièce anti-triche
│   ├── GameSessionManager.php  Orchestration. Le seul service qui lit l'heure, par
│   │                           ClockInterface injectée — d'où sa testabilité
│   └── Rawg/                   Client HTTP et service d'import, séparés pour être
│                               testables l'un sans réseau, l'autre sans base
├── Controller/                 Aucun $this->render() : #[Template] et un array
├── Twig/Components/            ScoreBadge, RevealGrid, GameCard, Pagination
└── Security/                   GameSessionVoter (IDOR), JsonAwareEntryPoint
```

---

## Décisions qui surprennent

- **Une partie a exactement un propriétaire.** `GameSession.user` et `.sessionId` s'excluent.
  Le constructeur est privé : on passe par `forUser()` ou `forGuest()`, ce qui rend
  l'invariant impossible à casser depuis un appelant.
- **Se connecter n'adopte pas les parties jouées en invité.** Sinon on jouerait dix parties
  anonymes pour ne garder que la meilleure au moment de s'inscrire.
- **Un jeu déjà joué ne se supprime pas** : ses manches portent l'historique. Le panel propose
  de retirer sa jaquette, ce qui le sort du tirage sans toucher à un seul score.
- **Un import comble, il n'écrase jamais.** Un titre corrigé à la main survit à tous les
  imports suivants — c'est la contrepartie d'avoir gardé l'édition admin complète.
- **La clé RAWG n'est jamais concaténée en PHP.** Un `scoped_client` la porte en paramètre de
  requête, et le statut HTTP est lu avant `toArray()` pour qu'aucune exception ne recopie
  l'URL — clé comprise — dans les logs.
- **Le tiret simple n'est pas un séparateur de sous-titre.** Découper dessus ferait de
  « half » une réponse valable pour *Half-Life 2*.
- **Les suites de chiffres doivent correspondre exactement.** Sans ce garde-fou, la tolérance
  de 3 fautes sur un titre long acceptait *Final Fantasy VIII* pour *Final Fantasy VII*.
- **Le filtre du catalogue admin paraît local, mais ne l'est pas.** Il est auto-soumis après
  un debounce et Turbo remplace le contenu ; filtrer vraiment côté navigateur ne verrait que
  les douze jeux de la page affichée.
- **Les migrations sont la source de vérité du schéma.** Jamais `doctrine:schema:update`.

Le raisonnement complet est dans [`docs/SPEC.md` §14](docs/SPEC.md).

---

## Contraintes du cours

| Contrainte | Où c'est couvert |
|---|---|
| App web retournant du HTML | Twig, toutes les routes de [§5](docs/SPEC.md) |
| Au moins deux ressources exposées | `Game` (CRUD admin) et `GameSession` (create / read / update) |
| Au moins un traitement de formulaire | `RegistrationFormType`, `GameFormType` (upload compris), `RawgImportType` — validation et CSRF |
| Assets (JS, CSS) | AssetMapper + Stimulus + CSS maison, 4 contrôleurs Stimulus |
| BDD relationnelle, ORM, Entity, Doctrine, migrations | PostgreSQL 16, 6 entités dont 2 ManyToMany, 4 migrations versionnées |
| Composants Twig et héritage | `base.html.twig` + héritage à 2 niveaux + 4 Twig Components |
| Authentification | `security-bundle`, `form_login`, 3 rôles, `GameSessionVoter` |
| Services | 8 services métier injectés, aucune logique dans les contrôleurs |
| *Aller plus loin* | Commande console d'import, API externe RAWG, panel admin, Voter, 181 tests |

---

## Tests & qualité

```bash
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction

symfony php vendor/bin/phpunit            # 181 tests
vendor/bin/phpstan analyse --no-progress  # level 6, 0 erreur
vendor/bin/php-cs-fixer check             # @Symfony
```

`symfony php` et non `vendor/bin/phpunit` : `.env.local` n'est pas chargé en environnement
`test` — c'est ce qui garantit des tests reproductibles — donc seule la CLI Symfony fournit
les identifiants du conteneur Docker.

Les deux règles structurantes du projet ne sont pas supposées, elles sont **verrouillées par
un test** : aucun titre de jeu dans le HTML d'une manche en cours, et 403 pour un visiteur
qui n'est pas propriétaire de la partie. Les tests fonctionnels s'isolent par une transaction
annulée en `tearDown()`, sans dépendance supplémentaire.

---

## CI et déploiement

Chaque PR et chaque push sur `main` lancent l'audit de sécurité, PHPUnit, PHPStan et PHP-CS-Fixer
([`ci.yml`](.github/workflows/ci.yml)). Un merge sur `main` dont tous les contrôles sont verts est
déployé sur <https://gameguesser.alwaysdata.net> : build de production dans GitHub, `rsync` vers le
serveur, puis `cache:clear` et migrations par SSH.

Le serveur garde seul son `.env.local` (secrets) et son `var/` (jaquettes, logs) : ils ne sont jamais
envoyés ni effacés ([`.deployignore`](.deployignore)).

Les versions sont calculées par [release-please](https://github.com/googleapis/release-please) à partir
des préfixes de commit (`fix:` → correctif, `feat:` → mineure, `feat!:` → majeure). Après chaque
déploiement, il tient à jour une PR de release ; la merger crée le tag, la release GitHub et le
`CHANGELOG.md`.

---

## Aller plus loin

- [`docs/SPEC.md`](docs/SPEC.md) — le cahier des charges : mécanique détaillée, modèle de
  données, routes, décisions et leur raisonnement, sécurité.
- [`CLAUDE.md`](CLAUDE.md) — conventions de code et décisions à ne pas défaire par
  inadvertance.

Données de jeux fournies par [RAWG](https://rawg.io/).

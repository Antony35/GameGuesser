<?php

declare(strict_types=1);

/**
 * Handwritten starter catalogue, used by the app:seed-games command.
 *
 * Covers are downloaded from the Steam CDN, whose URL only contains a numeric
 * app id: nothing in it can leak the answer. Every id below was checked against
 * the Steam store API, so a wrong cover cannot make a round unanswerable.
 *
 * Titles are cleaned up on purpose ("Dark Souls" rather than "DARK SOULS(tm):
 * REMASTERED"): the title is what the player has to type.
 *
 * @return list<array{
 *     title: string,
 *     steamAppId: int,
 *     releaseYear: int,
 *     genres: list<string>,
 *     platforms: list<string>,
 * }>
 */
return [
    ['title' => 'The Witcher 3: Wild Hunt', 'steamAppId' => 292030, 'releaseYear' => 2015, 'genres' => ['RPG', 'Action'], 'platforms' => ['PC', 'PlayStation 4', 'Xbox One', 'Nintendo Switch']],
    ['title' => 'Hades', 'steamAppId' => 1145360, 'releaseYear' => 2020, 'genres' => ['Roguelike', 'Action', 'Indie'], 'platforms' => ['PC', 'Nintendo Switch', 'PlayStation 5']],
    ['title' => 'Dark Souls', 'steamAppId' => 570940, 'releaseYear' => 2011, 'genres' => ['RPG', 'Action'], 'platforms' => ['PC', 'PlayStation 4', 'Xbox One', 'Nintendo Switch']],
    ['title' => 'Portal 2', 'steamAppId' => 620, 'releaseYear' => 2011, 'genres' => ['Puzzle', 'Shooter'], 'platforms' => ['PC', 'PlayStation 4', 'Xbox One']],
    ['title' => 'Stardew Valley', 'steamAppId' => 413150, 'releaseYear' => 2016, 'genres' => ['Simulation', 'RPG', 'Indie'], 'platforms' => ['PC', 'Nintendo Switch', 'PlayStation 4', 'Android']],
    ['title' => 'Hollow Knight', 'steamAppId' => 367520, 'releaseYear' => 2017, 'genres' => ['Metroidvania', 'Platformer', 'Indie'], 'platforms' => ['PC', 'Nintendo Switch', 'PlayStation 4']],
    ['title' => 'Celeste', 'steamAppId' => 504230, 'releaseYear' => 2018, 'genres' => ['Platformer', 'Indie'], 'platforms' => ['PC', 'Nintendo Switch', 'PlayStation 4']],
    ['title' => 'Grand Theft Auto V', 'steamAppId' => 271590, 'releaseYear' => 2013, 'genres' => ['Action', 'Adventure'], 'platforms' => ['PC', 'PlayStation 5', 'Xbox One']],
    ['title' => 'Red Dead Redemption 2', 'steamAppId' => 1174180, 'releaseYear' => 2018, 'genres' => ['Action', 'Adventure'], 'platforms' => ['PC', 'PlayStation 4', 'Xbox One']],
    ['title' => 'Terraria', 'steamAppId' => 105600, 'releaseYear' => 2011, 'genres' => ['Sandbox', 'Survival', 'Indie'], 'platforms' => ['PC', 'Nintendo Switch', 'PlayStation 4', 'Android']],
    ['title' => 'Cuphead', 'steamAppId' => 268910, 'releaseYear' => 2017, 'genres' => ['Platformer', 'Action', 'Indie'], 'platforms' => ['PC', 'Nintendo Switch', 'Xbox One']],
    ['title' => 'Elden Ring', 'steamAppId' => 1245620, 'releaseYear' => 2022, 'genres' => ['RPG', 'Action'], 'platforms' => ['PC', 'PlayStation 5', 'Xbox Series X/S']],
    ['title' => 'Cyberpunk 2077', 'steamAppId' => 1091500, 'releaseYear' => 2020, 'genres' => ['RPG', 'Action', 'Shooter'], 'platforms' => ['PC', 'PlayStation 5', 'Xbox Series X/S']],
    ['title' => 'Among Us', 'steamAppId' => 945360, 'releaseYear' => 2018, 'genres' => ['Party', 'Indie'], 'platforms' => ['PC', 'Nintendo Switch', 'Android', 'iOS']],
    ['title' => 'Subnautica', 'steamAppId' => 264710, 'releaseYear' => 2018, 'genres' => ['Survival', 'Adventure', 'Indie'], 'platforms' => ['PC', 'PlayStation 4', 'Nintendo Switch']],
    ['title' => 'Half-Life 2', 'steamAppId' => 220, 'releaseYear' => 2004, 'genres' => ['Shooter', 'Action'], 'platforms' => ['PC']],
    ['title' => 'Final Fantasy VII', 'steamAppId' => 39140, 'releaseYear' => 1997, 'genres' => ['RPG'], 'platforms' => ['PC', 'PlayStation 4', 'Nintendo Switch']],
    ['title' => 'Sekiro: Shadows Die Twice', 'steamAppId' => 814380, 'releaseYear' => 2019, 'genres' => ['Action', 'Adventure'], 'platforms' => ['PC', 'PlayStation 4', 'Xbox One']],
    ['title' => 'Doom Eternal', 'steamAppId' => 782330, 'releaseYear' => 2020, 'genres' => ['Shooter', 'Action'], 'platforms' => ['PC', 'PlayStation 4', 'Xbox One', 'Nintendo Switch']],
    ['title' => 'Disco Elysium', 'steamAppId' => 632470, 'releaseYear' => 2019, 'genres' => ['RPG', 'Indie'], 'platforms' => ['PC', 'PlayStation 4', 'Nintendo Switch']],
    ['title' => 'Outer Wilds', 'steamAppId' => 753640, 'releaseYear' => 2019, 'genres' => ['Adventure', 'Indie'], 'platforms' => ['PC', 'PlayStation 4', 'Xbox One', 'Nintendo Switch']],
    ['title' => "Baldur's Gate 3", 'steamAppId' => 1086940, 'releaseYear' => 2023, 'genres' => ['RPG', 'Strategy'], 'platforms' => ['PC', 'PlayStation 5', 'Xbox Series X/S']],
    ['title' => 'It Takes Two', 'steamAppId' => 1426210, 'releaseYear' => 2021, 'genres' => ['Adventure', 'Platformer'], 'platforms' => ['PC', 'PlayStation 5', 'Nintendo Switch']],
    ['title' => 'Slay the Spire', 'steamAppId' => 646570, 'releaseYear' => 2019, 'genres' => ['Roguelike', 'Strategy', 'Indie'], 'platforms' => ['PC', 'Nintendo Switch', 'PlayStation 4', 'iOS']],
    ['title' => "Don't Starve Together", 'steamAppId' => 322330, 'releaseYear' => 2016, 'genres' => ['Survival', 'Indie'], 'platforms' => ['PC', 'PlayStation 4', 'Nintendo Switch']],
];

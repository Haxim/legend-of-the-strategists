# The Legend of the Green Dragon

Legend of the Green Dragon is a text-based RPG originally developed by Eric Stevens and JT Traub as a remake of and homage to the classic BBS Door game, Legend of the Red Dragon, by Seth Able Robinson. You can play it at numerous sites, including http://www.lotgd.net/.

After checking out the developer forums at http://dragonprime.net, it seemed that development had stalled, and specifically, any movement toward more modern technologies and decoupling the game from its web UI was non-existent.

This package aims to offer a modern implementation of the original game ideas. It incorporates elements from [Daenerys](https://github.com/lotgd/core) originally authored by AustenMC and Basilius Sauter, but reduces the very ambigious scope for now.

## Requirements

- PHP 8.4 or later
- composer and symfony binaries available
- yarn or npm available
- MariaDB or MySQL with user and database already existing

## Installation

First, make a new directory clone this repository into it:

```shell
mkdir lotgd2
cd lotgd2
git clone https://github.com/lotgd/lotgd.git .
```

Then, either create a local environment file with the basic configuration, or add the environment variables to the 
virtual environment:

```shell
touch .env.local
php -r "print 'APP_SECRET=' . bin2hex(random_bytes(26)) . \"\n\";" >> .env.local
echo APP_ENV=dev >> .env.local
```

Then, we need to configure the database connection. Adjust the URL to your needs. We recommend to use MariaDB - compatibility
with other database types is not guaranteed right now.

```shell
echo DATABASE_URL="mysql://{username}:{password}@127.0.0.1:3306/{lotgd}?serverVersion=10.6.18-MariaDB&charset=utf8mb4" >> .env.local
```

Then, install the dependencies with composer and yarn (or npm) and build the javascript files:

```shell
composer install
yarn install
yarn run build
```

While developing, you can also run `yarn run watch` to directly compile the changes.

Finally, we initialize the database by running all migrations and loading the fixtures:

```shell
php bin/console doctrine:migrations:migrate first --quiet --no-interaction
php bin/console doctrine:migrations:migrate --quiet --no-interaction
php bin/console doctrine:fixtures:load --quiet --no-interaction
```

Finally, you can run a test server with:

```shell
symfony server:start
```

And access the webserver on `localhost:8000`.

Either build

## Applying Legend of the Strategists content

Run the content import after updating the game checkout. For the existing Compose setup, run this from the deployment directory.

```sh
docker compose exec web php bin/console lots:content:import
```

The command expects an installed game with the standard LotGD scenes, races and specialties. It updates their existing records, adds the new scenes and events, and can be run again on the same database. It leaves account, character and Discord-link records in place. The campaign catalogue and opponent, equipment and mentor tables are read directly from `lots-content-pack/`.

Docker Compose installations can use `./game/discord/lots up -d --build discord` to pick up changes to the Discord presentation.

### Sign-in

With Discord OAuth configured, the normal login screen only shows **Sign in
with Discord**. A new Discord login creates a game account. Existing
email/password players can use `/login?legacy=1` and then choose **Link Discord**
from their character list to keep the same account. Installations without Discord
OAuth still show the password form at `/login`.

### Local comment boards

Chester’s, the Field of Flowers and Stalkinghorse Tavern each have their own board shared by web and Discord players. The Purgatory Board is separate and only open to characters in political exile while they’re in Political Purgatory and out of combat. The District and ordinary Wilderness have no boards. Older posts there are retained but no longer shown. The Discord board opens privately from the utility row, but the posts themselves are visible to players visiting that location. Discord embeds show plain text. The Patreon Back Room at Chester’s has a separate board for linked accounts with an assigned Discord role other than `@everyone`.

Update an existing deployment with normal Doctrine migrations (no fixture reload) before enabling the new boards. Rebuild the Discord bot from the new checkout so it picks up the controls:

```sh
docker compose exec web php bin/console doctrine:migrations:migrate --no-interaction
./game/discord/lots up -d --no-deps --build discord
```

### Sleeping and rival challenges

The Public Square has free field sleeping; Chester rents rooms at the usual
price. **Sleep in the fields** and **Sleep in your room** take you straight back
to character select without signing you out. To resume, pick that character and
select **Wake up**. After 15 minutes without game activity, a living character
becomes a field sleeper automatically. Their next game action wakes them without
discarding any saved fight. Sleeping does not advance the news cycle or refill turns.
Background board refreshes do not count as activity.

The server-wide news cycle changes at midnight Alberta time (UTC−06:00
year-round). A character receives the reset when they next open or play the
game, not once for each day they missed. For a test server, set
`LOTS_NEWS_CYCLE_SECONDS=1800` in its Compose `.env` to use shared 30-minute
cycles on both web and Discord.

Look for field sleepers in the Public Square or ask Chester for the keys (level 4+).
The fields are free; using the keys costs four times what a room would cost
the challenger. Eligible sleepers are on another account, level 4 or above,
no more than one level below the challenger, and have gone to sleep within
the last 24 hours. Players have three separate PvP
attempts per news cycle. These do not consume Wilderness turns. The fight plays out in
rounds using equipment and stats. Defenders start at least at full credibility
for the encounter without changing their stored credibility. The challenger
starts with their current credibility. A challenger facing a higher-level rival
can use one specialty manoeuvre if they have a specialty. If the defender
wakes before the challenge starts, there is no fight. Once it starts, that
character’s game actions are paused for up to five minutes from the start.
They can check the challenge or play another character; an expired or
withdrawn challenge releases the defender without a result.
A winning challenger takes only the defender’s cash on hand and earns the base
XP equal to 10% of the defender’s pre-fight XP, adjusted for level difference.
The defender loses 5% of their XP but keeps their War Chest, credibility and
turns; a loss is reported in Character Mail and protects them from another
successful raid in that news cycle. Losing a fight you started costs 15% of
your XP and sends you to Political Purgatory. Winners at level 15 or above
do not gain PvP XP.
Run the Doctrine migrations before using these features. No content re-import
is required.

At Chester's, two Political Capital buys a permanent point of attack, defense
or maximum credibility (one drink per campaign, no lifetime cap). The leader’s
fundraising dinner costs five Money a plate, once per
news cycle; advice there can improve or worsen defence for up to 12 PvE
combat rounds.

### Campaign Bus

At level 12, buy the bus in the Public Square for 8,000 Money. It grants
+1 defence until the next campaign victory. Once per news cycle you can drive
to either the Centre Street Dairy Queen or the Stalkinghorse Tavern if you’ve
discovered that stop on foot. The bus does not grant any extra fights or bypass
the Emergency Blizzard limits. Discovered stops are remembered after a win,
but the bus must be purchased again.

### Old campaign stories, the Centre Street Dairy Queen, dossiers and mail

- Ask Chester for an old campaign story once per news cycle. You might hear
  a Zune exclusive and gain an extra Wilderness turn if you have room for one.
- The **Centre Street Dairy Queen** is a rare Wilderness discovery. Its
  **Emergency Blizzard** is spent automatically to survive one otherwise-fatal
  Wilderness round, restores a quarter of maximum credibility, and stops
  auto-fighting. Hold at most one. It cannot be used in PvP, Purgatory or the
  Final Challenge.
- Corey Hogan at the rare Stalkinghorse Tavern sells dossiers about rival
  characters, limited to public records and equipped tactics.
- Private character mail stays in the game. The Morning Briefing records
  the latest 30 notable game results, 15 per page, not private correspondence.

### Verifying the web build

The public login footer shows a short Git revision when the application is run
from a Git checkout. Symfony stamps the revision when compiling its container
cache. On Rackbox, recreate the web service and rebuild the production cache
after checking out a release or rolling it back, as the deploy script does.
Check the login footer after deployment; the underlying `data-build-revision`
attribute contains the complete commit ID. Packaged builds without Git metadata
omit the label.

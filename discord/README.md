# Legend of the Strategists • private Discord pilot

One test guild, one Discord user, one manually assigned character. Run /lots to resume privately.
Use the buttons to navigate and fight. Refresh after a web move. Shop tables, forms and
other non-battle attachments still require the website. No new public port or database migration.
The bot connects to Discord over the outbound Gateway and launches the same Symfony
GameLoop via a local PHP command per interaction. Its PHP runtime comes from lots-web:dev.
Only run this on a private development installation. Upstream lists all characters without
per-user ownership. Do not invite players or expose dev mode or the default admin account.
Do not play simultaneously in both clients. Discord actions lock the character and rotate
button keys, but the existing web controllers do not participate in that lock.

## Rackbox setup

Start with the existing database and web services running in /opt/lots and the fork in
/opt/lots/game, with vendor installed and an existing lots-web:dev image. The wrapper
uses both Compose files so the bot joins lots_default and uses the same MariaDB.
Use the wrapper for Compose operations while the bot is installed. Avoid --remove-orphans
on the base file alone.

1. From /opt/lots, list the characters and pick a test ID. The first stage check may
   initialize that character's stage. Substitute its actual number for 1.

    docker compose exec web php bin/console dbal:run-sql 'SELECT id, name FROM `character`'
    ./game/discord/lots build discord
    ./game/discord/lots run --rm --no-deps discord php bin/console lots:discord 1

Expect a JSON object with name, title, stats and actions. If this fails, stop and inspect
the error before adding credentials. Do not reload fixtures. The bot mounts the source
read-only, with a separate writable Symfony cache under var.

2. Create a dedicated application at https://discord.com/developers/applications .
   On Bot, create/reset and save its bot token privately. Leave all privileged intents off.
   Install it to a private test server with bot and applications.commands scopes,
   View Channels and Send Messages. No Administrator, public interaction endpoint or
   Message Content intent is needed. Leave Interactions Endpoint URL blank.
   Enable Discord Developer Mode in Settings > Advanced. Copy the server ID and
   your user ID from their context menus. Use numeric IDs, not display names.

3. Edit /opt/lots/.env (outside Git, chmod 600). Append these values once, replacing
   all placeholders. Never share the token, the expanded Compose config or .env.

       LOTS_GUILD=your_server_id
       LOTS_USER=your_discord_user_id
       LOTS_CHARACTER=the_numeric_character_id
       LOTS_BOT_TOKEN=your_discord_bot_token

4. From /opt/lots run

       ./game/discord/lots up -d --no-deps discord
       ./game/discord/lots logs --tail=30 discord

   Wait for Ready. The bot registers only /lots in the specified guild. In a permitted
   channel, run /lots, choose a location, then refresh the browser with the same
   character. Navigate in the browser and use Refresh in Discord. A button from a
   previous turn should show the current scene without executing an obsolete move.
   The command is discoverable by other members but their requests are denied.

5. Stop and remove only the bot with

       ./game/discord/lots rm -sf discord

   Remove the app from the test server and revoke the token when finished.
   Rebuild the discord service after changing Node code or its base image.
   For local UI tests use npm ci --ignore-scripts and npm test in game/discord.

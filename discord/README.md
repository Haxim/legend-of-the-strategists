# Legend of the Strategists on Discord

Linked players can use /lots in the configured server and choose any character they own.
Their character menu and game screen are private to them. Players can have up to five
characters across the website and Discord.

## Update the existing rackbox installation

1. Back up the game database, pull the branch, and run the migrations from /opt/lots.

       docker compose exec web php bin/console doctrine:migrations:migrate --no-interaction

   Do not reload fixtures. This migration assigns the legacy character pool to
   admin@example.com if that account still has ROLE_ADMIN. If it was renamed or removed,
   the legacy characters stay in the database without an owner. New characters are
   assigned to the account that creates them.

2. On the Discord app's OAuth2 page, add the exact redirect
   https://game.thestrategists.ca/auth/discord/callback. Leave the bot installed in its
   current server and keep Interactions Endpoint URL blank for the Gateway connection.

3. Set the following environment variables on the Symfony **web service**. If using the
   existing bind mount, add them to /opt/lots/game/.env.local, including the OAuth client
   secret from the Discord app. Make the file readable by the web process and restrict
   access to it on the host. Keep it out of Git. Use the Application ID and client
   secret here. The bot token is a different credential.

       LOTS_DISCORD_CLIENT_ID=your_application_id
       LOTS_DISCORD_CLIENT_SECRET=your_oauth_client_secret
       LOTS_DISCORD_REDIRECT_URI=https://game.thestrategists.ca/auth/discord/callback

   Behind Cloudflare, verify that Symfony sees HTTPS for secure session cookies. Keep
   Access in front of the development instance when testing. Open the game through the
   same HTTPS hostname for the full login flow.

4. In /opt/lots/.env keep LOTS_GUILD and LOTS_BOT_TOKEN. LOTS_USER and LOTS_CHARACTER
   are obsolete. Set LOTS_WEB_URL only if your deployment uses a different hostname.
   Rebuild the bot because its JavaScript is part of its image.

       ./game/discord/lots up -d --no-deps --build discord
       ./game/discord/lots logs --tail=30 discord

5. In a signed-out browser, use **Sign in with Discord** to register a player. Create
   two characters and run /lots to choose either. Use **Link Discord** from a signed-in
   game account to keep its existing characters instead of registering a separate
   account. One Discord identity can belong to one game account.

   Test with a second user. Confirm that their roster is separate and that opening a
   character URL belonging to the first user is denied. Verify that submitting the
   character form beyond the configured limit fails. Check the browser and Discord
   against the same owned character in sequence. Web and Discord serialize moves on the
   same character, so each platform should show the other’s latest turn and credibility.

### Before inviting beta players

- Confirm Rackbox deployed the SHA on `lots-release`. The GitHub gate verifies
  an isolated installation; it does not confirm the public server was updated.
- On a phone, use a signed-out browser to sign in with Discord, create a test
  character, and make sure the roster, Wilderness fight and shop entry fit
  without horizontal scrolling. The login page should have no debug toolbar.
- Open `/lots` in the Discord app with that same test character. Make one move
  on the web and refresh in Discord, then move in Discord and refresh the web.
  Check that credibility, turns and location match. A button from an earlier
  Discord view should show the current scene without playing another move.
- At Chester’s, check the back room with one role-bearing test account and one
  account with only `@everyone`. The latter should never see its board.

For a new bot installation, install the Discord application to your test server with the
bot and applications.commands scopes and View Channels and Send Messages. No privileged
intents or public bot webhook are required.

Stop and remove the bot with `./game/discord/lots rm -sf discord`. Keep using the
two-file wrapper while the bot is installed. Avoid --remove-orphans on the base file alone.

### Patreon Back Room at Chester’s

A linked account needs at least one assigned role other than `@everyone` in
`LOTS_GUILD`. This checks Discord roles, not Patreon billing or invite method.
Signing up with email first is fine: link the same Discord account from within
LOTS. Members without roles cannot enter, read, refresh, or post to the board.

The Compose overlay connects the web and Discord game clients to an authenticated
role lookup inside the existing bot container. Keep both services on the same
`APP_SECRET`; don’t publish port 9797. No new Discord token, OAuth scope, or
privileged gateway intent is needed. Deploy with the two-file wrapper so both
containers pick up the lookup configuration. If verification is unavailable,
the room is closed and the regular bar still works.

### Reserved cast names

New characters cannot use reserved cast or NPC names, including common
spacing, punctuation, and capitalization variants. Existing characters are
unaffected. To grant a cast member access to only their own name variants,
set `LOTS_CAST_DISCORD_IDS` in `/opt/lots/.env` and recreate the web service.
For example, with an illustrative Discord user ID:

```dotenv
LOTS_CAST_DISCORD_IDS='{"corey":"123456789012345678"}'
```

Recognized keys are `corey`, `carter`, `shannon`, `zain`, `annalise`,
`leah`, `haxim`, and `chester`. Omit keys that should remain reserved
for everyone. The exception uses the Discord user ID linked to the signed-in
game account, not a Discord display name, role, or submitted ID.

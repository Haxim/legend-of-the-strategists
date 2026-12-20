# Optional email accounts on Rackbox

Discord remains the primary sign-in option. Existing Discord and legacy-password
accounts can sign in as before. Players signing up by email choose a password
only after receiving a verification link. Password recovery is available for
accounts created through this new verified flow. Email never merges or links
accounts or gives access to Discord-only features. Cloudflare Access still applies
to signups and email links while the game is behind it.

1. Deploy the release and run the database migration before enabling signup.
2. Choose an approved transactional SMTP service and verify the sender (including
   any DNS records your mail provider requires). Put the following in the existing
   Rackbox Compose environment file (normally `/opt/lots/.env`), not in Git or chat.
   Percent-encode the SMTP username and password in the DSN.

   ```dotenv
   LOTS_EMAIL_ACCOUNTS_ENABLED=1
   LOTS_EMAIL_FROM=game@example.com
   LOTS_EMAIL_PUBLIC_ORIGIN=https://game.thestrategists.ca
   MAILER_DSN=smtps://USERNAME:PASSWORD@smtp.example.com:465
   # For servers using mandatory STARTTLS instead:
   # MAILER_DSN='smtp://USERNAME:PASSWORD@smtp.example.com:587?require_tls=true'
   ```

3. Recreate the web container with the project’s base compose file and the
   `game/discord/compose.yaml` overlay. If all visitors appear to be the proxy,
   they share its request quota. Only set `SYMFONY_TRUSTED_PROXIES` to a verified
   last-hop address/range after confirming the origin is not directly reachable
   and the proxy appends the real client IP. Do not trust arbitrary IPs.
4. Test signup, login, and reset from a browser with a disposable mailbox you
   control. Keep production request-body logging, the Symfony profiler, and the
   mail provider’s email click tracking disabled for these links. The link carries
   its code in a URL fragment; if a mail client strips it, open the link and paste
   the part after the # into the code field.

Signup is off by default. If configuration is absent, the forms stay hidden.
If SMTP rejects a delivery, the pending ticket is removed and no account is created.
The app logs `LOTS account email transport failed.` without including the transport
error or credentials. To turn off signup and recovery, set
`LOTS_EMAIL_ACCOUNTS_ENABLED=0` and recreate the web container. Existing email
players can still sign in at `/login?legacy=1`. Do not roll back the migration
after players sign up; that removes their verification and recovery state.

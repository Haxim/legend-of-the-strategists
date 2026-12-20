# LOTS podcast releases on Rackbox

The public briefing shows up to three releases from the last 48 hours. Leah adds her line once per character for the newest Balance of Power episode from the last seven days. Both use the same cached, public Acast data. Gameplay doesn't call external feeds, wait on them, or spend actions.

After the release and regular migrations are installed, run the refresh once from Rackbox:

```sh
cd /opt/lots
./game/discord/lots exec -T --user www-data web php bin/console lots:podcasts:refresh
```

Run the same command every 15 minutes. If using the included systemd unit and timer:

```sh
sudo install -m 0644 /opt/lots/game/discord/systemd/lots-podcasts-refresh.{service,timer} /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now lots-podcasts-refresh.timer
sudo systemctl list-timers lots-podcasts-refresh.timer
```

If a feed is unavailable, the other feeds still update, cached items naturally age out, and ordinary gameplay is unaffected. Check `journalctl -u lots-podcasts-refresh.service` for refresh errors. No feed credentials are needed.

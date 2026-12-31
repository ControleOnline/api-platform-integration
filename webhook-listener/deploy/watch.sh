#!/bin/sh
# Watchdog, one integration at a time: a listener that stopped or whose oldest event waits too long is
# restarted alone. Prints one line per problem; "watch.sh status" only prints (used by the external alert).
bad=0
for unit in $(systemctl list-unit-files 'webhook-listener@*.service' --state=enabled --no-legend | awk '{print $1}') \
            $(systemctl list-units --all 'webhook-listener@*.service' --no-legend --plain | awk '{print $1}'); do echo "$unit"; done | sort -u | grep -v '@\.service$' > /run/webhook-watch.units
while read -r unit; do
  name=${unit#webhook-listener@}; name=${name%.service}
  why=$(/usr/local/bin/node -e '
    const fs = require("fs"); const min = (ms) => Math.round((Date.now() - ms) / 60000);
    try {
      const s = JSON.parse(fs.readFileSync(process.argv[1], "utf8"));
      if (min(s.at) > 4) console.log(`sem sinal ha ${min(s.at)} min`);
      else if (s.oldestMs > 15 * 60000) console.log(`evento esperando ha ${Math.round(s.oldestMs / 60000)} min`);
    } catch { console.log("parado"); }' "/run/webhook-listener-$name/state.json")
  [ -n "$why" ] || continue
  bad=1; echo "$name: $why"
  [ "${1:-}" = status ] && continue
  mark="/run/webhook-watch.$name"
  [ -f "$mark" ] && [ $(( $(date +%s) - $(stat -c %Y "$mark") )) -lt 600 ] && continue
  touch "$mark"; systemctl restart "$unit"
done < /run/webhook-watch.units
[ "${1:-}" = status ] && exit $bad
exit 0

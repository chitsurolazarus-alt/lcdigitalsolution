#!/bin/bash
# Adds the 5 minute timer (new emails, bank payments, phone notifications) to this account's cron jobs, once.
# The jobs that are there already are never changed. A copy is kept first, and it is put back if anything is missing afterwards.
H="${HOMEDIR:-/home/lcdigita}"; C="${CRONTAB_BIN:-crontab}"; B="$H/lc-app/storage/cron-jobs-before-timer.txt"
OLD="$("$C" -l 2>/dev/null)" || { echo "timer: could not read the cron jobs, nothing changed"; exit 0; }
[ -n "$OLD" ] || { echo "timer: the list came back empty, nothing changed"; exit 0; }
if printf '%s\n' "$OLD" | grep -v '^[[:space:]]*#' | grep -q 'cron\.php watch'; then echo "timer: already there"; exit 0; fi
umask 077; printf '%s\n' "$OLD" > "$B" || { echo "timer: could not keep a copy, nothing changed"; exit 0; }
printf '%s\n%s\n' "$OLD" "*/5 * * * * /usr/local/bin/php $H/lc-app/cron.php watch >/dev/null 2>&1" | "$C" - || { "$C" "$B"; echo "timer: not accepted, nothing changed"; exit 0; }
NEW="$("$C" -l 2>/dev/null)"
if [ "$(printf '%s\n' "$NEW" | grep -Fxc -f "$B")" -lt "$(grep -c '' "$B")" ]; then "$C" "$B"; echo "timer: something was missing, the old list is back"; exit 0; fi
echo "timer: added"

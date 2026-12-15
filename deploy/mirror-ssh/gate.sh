#!/bin/bash
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C
umask 077
cd /
IFS= read -r request || exit 64
deploy=/root/bin/naija-mirror-deploy
state=/var/lib/mirror-release
[[ -x $deploy && -d $state ]] || exit 69
if [[ $request == check ]]; then
    echo 'Mirror release gate ready'
    exit 0
fi
[[ $request =~ ^(staging|production)\ (sha-[0-9a-f]{12})\ recovery-verified$ ]] || exit 64
target=${BASH_REMATCH[1]}
tag=${BASH_REMATCH[2]}
exec 9>"$state/lock"
flock -n 9 || exit 75
if [[ $target == production ]]; then
    [[ -s $state/staged && $(<"$state/staged") == "$tag" ]] || { echo 'Stage this exact version first'; exit 65; }
else
    : > "$state/staged"
fi
# The existing Coolify helper handles image convergence, migrations and health.
# Keep diagnostics on the server. No service output goes to a public Actions log.
if ! HOSTINGER_RECOVERY_VERIFIED=yes "$deploy" "$target" "$tag" </dev/null >"$state/last-run.log" 2>&1; then
    echo 'Release failed. Inspect the restricted VPS log.'
    exit 1
fi
if [[ $target == staging ]]; then
    printf '%s\n' "$tag" > "$state/staged"
else
    curl -fsS --max-time 20 https://thenaijamirror.com/up >/dev/null
    : > "$state/staged"
fi
echo "$target $tag completed"

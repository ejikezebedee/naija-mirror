#!/bin/bash
# Called as root from this directory, with a single dedicated Ed25519 public key on stdin.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C
umask 077
[[ $EUID == 0 && -x /root/bin/naija-mirror-deploy && -f gate.sh ]] || exit 69
grep -q HOSTINGER_RECOVERY_VERIFIED /root/bin/naija-mirror-deploy
IFS=' ' read -r kind key comment
[[ $kind == ssh-ed25519 && $key =~ ^[A-Za-z0-9+/=]+$ ]] || exit 64
printf 'ssh-ed25519 %s\n' "$key" | ssh-keygen -lf - | grep -q '(ED25519)'
user=mirror-release
home=/var/lib/mirror-ssh
gate=/usr/local/sbin/mirror-release-gate
rules=/etc/sudoers.d/mirror-release
if id "$user" >/dev/null 2>&1 || [[ -e $home || -e $gate || -e $rules || -e /var/lib/mirror-release ]]; then
    echo 'Existing release configuration. Review before changing it.'
    exit 73
fi
command -v sudo >/dev/null
bash -n gate.sh
tmp=$(mktemp)
trap 'rm -f -- "$tmp"' EXIT
printf '%s ALL=(root) NOPASSWD: %s ""\n' "$user" "$gate" > "$tmp"
visudo -cf "$tmp"
useradd --system --no-create-home --home-dir "$home" --shell /bin/sh --user-group "$user"
install -d -o root -g root -m 0755 "$home" "$home/.ssh"
install -d -o root -g root -m 0700 /var/lib/mirror-release
install -o root -g root -m 0755 gate.sh "$gate"
install -o root -g root -m 0440 "$tmp" "$rules"
cat > "$tmp" <<'EOF'
#!/bin/sh
printf '%s\n' "$SSH_ORIGINAL_COMMAND" | /usr/bin/sudo -n /usr/local/sbin/mirror-release-gate
EOF
install -o root -g root -m 0755 "$tmp" "$home/entry"
sudo -u "$user" env SSH_ORIGINAL_COMMAND=check "$home/entry"
printf 'restrict,command="%s/entry" ssh-ed25519 %s mirror-actions\n' "$home" "$key" > "$tmp"
install -o root -g root -m 0644 "$tmp" "$home/.ssh/authorized_keys"

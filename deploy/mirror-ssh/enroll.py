"""One-time owner workstation enrollment. Requires Python 3, OpenSSH and an authenticated GitHub CLI."""
import base64
import hashlib
import io
import json
import pathlib
import re
import subprocess
import tarfile
import tempfile

REPO = "ejikezebedee/naija-mirror"
ENV = "mirror-vps"
API = f"repos/{REPO}/environments/{ENV}"
FINGERPRINT = "SHA256:P18FpKROtsk9RcUq1eyoBzOHe0Z59sCOgKNTQzfowEw"
HERE = pathlib.Path(__file__).resolve().parent


def run(*cmd, data=None):
    return subprocess.run(cmd, input=data, stdout=subprocess.PIPE, check=True).stdout


def api(path, body=None, method="PUT"):
    if body is None:
        return json.loads(run("gh", "api", path))
    return run("gh", "api", path, "--method", method, "--input", "-", data=json.dumps(body).encode())


def main():
    owner = api("user")
    if owner["login"] != REPO.split("/")[0]:
        raise SystemExit("Use the repository owner's GitHub CLI session.")
    if any(e["name"].lower() == ENV for e in api(f"repos/{REPO}/environments?per_page=100")["environments"]):
        raise SystemExit("Environment exists. Review it manually before re-enrolling.")
    config = run("ssh", "-G", "kvm4").decode()
    host = re.search(r"^hostname (\S+)$", config, re.M)[1]
    if host in ("kvm4", "localhost") or not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9.-]+", host):
        raise SystemExit("Check your existing kvm4 SSH alias.")
    with tempfile.TemporaryDirectory() as temp:
        path = pathlib.Path(temp)
        pinned = path / "hosts"
        key = path / "key"
        hostkey = run("ssh-keyscan", "-T", "8", "-t", "ed25519", host).splitlines()
        for line in hostkey:
            parts = line.split()
            if len(parts) != 3 or parts[1] != b"ssh-ed25519":
                continue
            digest = hashlib.sha256(base64.b64decode(parts[2], validate=True)).digest()
            if "SHA256:" + base64.b64encode(digest).decode().rstrip("=") == FINGERPRINT:
                public = b" ".join(parts[1:])
                break
        else:
            raise SystemExit("VPS host identity mismatch. Nothing changed.")
        pinned.write_bytes(host.encode() + b" " + public + b"\n")
        opts = ["-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes", "-o", "HostKeyAlgorithms=ssh-ed25519",
                "-o", "GlobalKnownHostsFile=none", "-o", f'UserKnownHostsFile="{pinned.as_posix()}"',
                "-o", "HostKeyAlias=" + host, "-o", "ClearAllForwardings=yes", "-o", "ForwardAgent=no"]
        run("ssh", *opts, "kvm4", 'test "$(id -u)" = 0 && test -x /root/bin/naija-mirror-deploy && ! id mirror-release 2>/dev/null')
        run("ssh-keygen", "-q", "-t", "ed25519", "-C", "mirror-release", "-f", str(key), "-N", "")
        bundle = io.BytesIO()
        with tarfile.open(fileobj=bundle, mode="w") as archive:
            for name in ("gate.sh", "install.sh"):
                content = (HERE / name).read_bytes().replace(b"\r\n", b"\n")
                info = tarfile.TarInfo(name)
                info.size = len(content)
                archive.addfile(info, io.BytesIO(content))
        pubkey = key.with_suffix(".pub").read_text().split()[1]
        if not re.fullmatch("[a-zA-Z0-9+/=]+", pubkey):
            raise SystemExit("Invalid public key")
        api(API, {"reviewers":[{"type":"User","id":owner["id"]}],"prevent_self_review":False,
                  "deployment_branch_policy":{"protected_branches":False,"custom_branch_policies":True}})
        api(API + "/deployment-branch-policies", {"name":"main","type":"branch"}, "POST")
        for name, value in (("MIRROR_HOST",host),("MIRROR_HOST_KEY",public.decode())):
            run("gh", "variable", "set", name, "-R", REPO, "--env", ENV, "--body", value)
        run("gh", "secret", "set", "MIRROR_SSH_KEY", "-R", REPO, "--env", ENV, data=key.read_bytes())
        setup = """set -eu; umask 077; d=$(mktemp -d); cd "$d"
trap 'rm -f gate.sh install.sh; rmdir "$d"' EXIT
tar -xf - gate.sh install.sh
echo 'ssh-ed25519 PUBLIC' | bash install.sh""".replace("PUBLIC", pubkey)
        run("ssh", *opts, "kvm4", setup, data=bundle.getvalue())
        reply = run("ssh", "-F", "none", *opts, "-o", "IdentitiesOnly=yes", "-i", str(key),
                    "mirror-release@" + host, "check")
        if reply.strip() != b"Mirror release gate ready":
            raise SystemExit("Unexpected gate response. Inspect server before deploying.")
        print("Restricted SSH check passed. Run Mirror SSH release with target check on main.")


if __name__ == "__main__":
    main()

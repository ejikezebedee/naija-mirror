"""Bootstrap the isolated translator from the owner's trusted working copy."""
from pathlib import Path
import io
import subprocess
import tarfile

base = Path(__file__).resolve().parent
bundle = io.BytesIO()
with tarfile.open(fileobj=bundle, mode="w") as archive:
    for name in ("Dockerfile", "engine.py", "weights.py"):
        data = (base / name).read_bytes().replace(b"\r\n", b"\n")
        info = tarfile.TarInfo(name)
        info.size = len(data)
        archive.addfile(info, io.BytesIO(data))
script = (base / "install.sh").read_text(encoding="utf-8")
import base64
import hashlib
import re
import tempfile

FINGERPRINT = "SHA256:P18FpKROtsk9RcUq1eyoBzOHe0Z59sCOgKNTQzfowEw"


def run(*cmd):
    return subprocess.check_output(cmd)


def provision():
    config = run("ssh", "-G", "kvm4").decode(errors="replace")
    host = next((fields[1] for line in config.splitlines()
                 if len(fields := line.split()) == 2 and fields[0].lower() == "hostname"), "")
    admin = ["-o", "PasswordAuthentication=no", "kvm4"]
    if not host or host.lower() == "kvm4":
        identity = pathlib.Path.home() / ".ssh" / "hostinger-kvm4"
        if not identity.is_file():
            raise SystemExit("No kvm4 SSH alias or hostinger-kvm4 identity in this Windows profile. No changes.")
        host = "145.223.117.153"
        admin = ["-o", "PasswordAuthentication=no", "-o", "IdentitiesOnly=yes", "-i", str(identity), "root@" + host]
    if host == "localhost" or not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9.-]+", host):
        raise SystemExit("Check your existing kvm4 SSH alias.")
    with tempfile.TemporaryDirectory() as temp:
        path = pathlib.Path(temp)
        pinned = path / "hosts"
        key = path / "key"
        # Public server identity checked in the Hostinger console, not a client credential.
        public = b"ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDPdTTNTGDx255YXGu8ERrib/v+bPFBGMLaShmmziXnb"
        digest = hashlib.sha256(base64.b64decode(public.split()[1], validate=True)).digest()
        if "SHA256:" + base64.b64encode(digest).decode().rstrip("=") != FINGERPRINT:
            raise SystemExit("VPS host identity mismatch. Nothing changed.")
        pinned.write_bytes(host.encode() + b" " + public + b"\n")
        opts = ["-o", "StrictHostKeyChecking=yes", "-o", "HostKeyAlgorithms=ssh-ed25519",
                "-o", "GlobalKnownHostsFile=none", "-o", f'UserKnownHostsFile="{pinned.as_posix()}"',
                "-o", "HostKeyAlias=" + host, "-o", "ClearAllForwardings=yes", "-o", "ForwardAgent=no"]
        subprocess.run(["ssh", *opts, *admin, script], input=bundle.getvalue(), check=True)


if __name__ == "__main__":
    provision()

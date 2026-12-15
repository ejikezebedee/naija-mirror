"""Offline test of the exact enrollment payload. No SSH or Docker access."""
from pathlib import Path
import io
import subprocess
import tarfile
import tempfile
from unittest.mock import patch
import provision

for use_alias in [True, False]:
    with tempfile.TemporaryDirectory() as d:
        path = Path(d)
        (path / ".ssh").mkdir()
        (path / ".ssh" / "hostinger-kvm4").touch()
        config = b"hostname mirror.example.org\r\n" if use_alias else b"hostname kvm4\r\n"
        with patch.object(Path, 'home', return_value=path), patch.object(provision, 'run', return_value=config), patch.object(subprocess, 'run') as ssh:
            provision.provision()
            ssh.assert_called_once()
            args = ssh.call_args.args[0]
            assert args[0] == "ssh" and "StrictHostKeyChecking=yes" in args
            assert args[-2] == ("kvm4" if use_alias else "root@145.223.117.153")
            assert 'docker build' in args[-1]
            with tarfile.open(fileobj=io.BytesIO(ssh.call_args.kwargs["input"])) as archive:
                assert archive.getnames() == ['Dockerfile','engine.py','weights.py']
                for name in archive.getnames():
                    assert b"\r" not in archive.extractfile(name).read()
print("Both bootstrap paths passed")

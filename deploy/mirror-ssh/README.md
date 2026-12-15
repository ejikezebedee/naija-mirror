# The Naija Mirror release account

Only the owner can dispatch Mirror SSH release from main. A push never deploys. The environment also requires the owner's review. The workflow never needs the owner's SSH key, a Coolify token, or membership in the docker group.

## One-time enrollment
From a trusted checkout on the owner's PC with the existing root kvm4 alias, OpenSSH and GitHub CLI signed in as the owner, review these files and run `python deploy/mirror-ssh/enroll.py` from the repository root. This is an administrative operation. The script checks the host against the Ed25519 fingerprint verified through hPanel on 15 December 2026. It creates a new main-only mirror-vps environment with owner review, sets two variables, encrypts a fresh SSH key into the environment secret through gh, installs the restricted account via the existing admin connection and tests check. The temporary private key is removed when the process exits. No key goes into the repository or a chat. Existing environments or accounts require manual review. If setup is interrupted, check both sides before retrying.

## Use
1. Run `gh workflow run mirror-release.yml --ref main -f target=check` and approve the environment after checking the ref and actor. Expected output is "Mirror release gate ready". This does not deploy.
2. Confirm successful main CI and Production image runs for the exact revision. Check the Hostinger recovery point in hPanel. Never acknowledge a recovery point that has not been checked.
3. Choose staging in Actions, enter the full current main commit SHA in confirm, check recovery and approve the deployment. Validate the staging site, login, mail configuration and migrations.
4. Only with explicit production authorization, repeat with production and the same SHA. Check the public homepage, /up and /reader. The gate rejects a missing, different or already consumed staging record. Re-runs are disabled. Use a fresh dispatch.
5. On failure inspect /var/lib/mirror-release/last-run.log on the VPS privately. Stop on migration errors and assess schema compatibility before reapplying a previous release. No automatic rollback or full VPS restore.

## Scope and revocation
The forced command has no general shell or forwarding. Its sudo rule allows a single no-argument gate. A key holder could invoke the gate outside Actions so protect the environment and rotate the key immediately on suspected exposure. To revoke, remove the mirror-release authorized key and sudo rule as administrator and delete MIRROR_SSH_KEY from mirror-vps. Never remove the owner's access. No change to sshd, site backups, firewall or non-Mirror services.

The verified live release helper requires HOSTINGER_RECOVERY_VERIFIED=yes. Older infrastructure notes about local pre-deploy backups are historical. The helper is responsible for migrations and health checks.

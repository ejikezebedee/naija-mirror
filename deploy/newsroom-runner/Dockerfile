# syntax=docker/dockerfile:1.7
# The Naija Mirror newsroom server runner (docs/newsroom/SERVER-RUNNER.md): the daily newsroom run, in its own
# container, without the owner's PC. Build from the repository root (the build reads Dockerfile.dockerignore next to
# this file, so only the newsroom plugin and this folder go into the image):
#   docker build -f deploy/newsroom-runner/Dockerfile -t naija-mirror-newsroom-runner:local .
#
# Three users, so the operating system keeps the keys away from the AI:
#   root (only SETUID, SETGID and KILL; see docker-compose.yml)            the clock and the run orchestrator: read the
#                                                                           owner's key files, start and stop the two below
#   nmrunner 10001                                                          the fixed runner program (nm-run.mjs), gets
#                                                                           only the keys of its step, as environment
#   nmstage  10002                                                          the AI stages (claude -p): no newsroom key,
#                                                                           cannot read the key files
# No secret is ever baked into the image: the owner's files are mounted at run time (read-only).

# Pinned by digest (Docker Hub, node 22.23.4 on Debian 12 slim, 2026-11-05).
FROM node:22.23.4-bookworm-slim@sha256:5ec23b7c622b00547753bc6ffd78085dd868a68aeb41c8e0a1418f033e13d96d

# Claude Code, pinned to the version the PC runs; change it deliberately and run the self-test after.
ARG CLAUDE_CODE_VERSION=2.1.339

ENV NODE_ENV=production \
    TZ=Africa/Lagos \
    NM_TIMEZONE=Africa/Lagos \
    NM_RUNNER_UID=10001 \
    NM_STAGE_UID=10002 \
    NM_DESK_GID=10000 \
    NM_DATA_ROOT=/var/lib/newsroom \
    NM_SECRETS_DIR=/run/newsroom-secrets \
    NM_CONFIG_DIR=/etc/newsroom-runner \
    NM_STATUS_DIR=/var/lib/newsroom-status \
    NM_PLUGIN=/opt/newsroom/plugin \
    DISABLE_AUTOUPDATER=1 \
    NPM_CONFIG_UPDATE_NOTIFIER=false

RUN apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates \
 && rm -rf /var/lib/apt/lists/*

# npm checks the package against the registry's integrity hash.
RUN npm install -g --no-fund --no-audit "@anthropic-ai/claude-code@${CLAUDE_CODE_VERSION}" \
 && npm cache clean --force \
 && claude --version

RUN groupadd --gid 10000 nmdesk \
 && useradd --uid 10001 --gid 10000 --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin nmrunner \
 && useradd --uid 10002 --gid 10000 --no-create-home --home-dir /var/lib/newsroom/stage-home --shell /usr/sbin/nologin nmstage

# The plugin, read-only for everyone but root (and root's file system is read-only at run time anyway).
COPY newsroom-plugin /opt/newsroom/plugin
COPY deploy/newsroom-runner/bin/ /usr/local/bin/
COPY deploy/newsroom-runner/schedule.example.json /opt/newsroom/schedule.example.json
RUN chown -R root:root /opt/newsroom /usr/local/bin/newsroom-run /usr/local/bin/newsroom-ctl \
 && chmod -R u=rwX,go=rX /opt/newsroom \
 && chmod 755 /usr/local/bin/newsroom-run /usr/local/bin/newsroom-ctl \
 && node --check /opt/newsroom/plugin/runner/linux/newsroom-run.mjs \
 && node --check /opt/newsroom/plugin/runner/linux/scheduler.mjs

# The data volume's starting layout. Docker copies it, with owners and modes, into a new named volume.
#   desks/            setgid + sticky: shared by runner and stages, but only a file's owner can delete or rename it
#   stage-home/       the AI stages' home (Claude Code's own settings and session records)
#   state/            root only: timetable switch, claims (one start per desk per day), locks
RUN install -d -o root -g root -m 755 /var/lib/newsroom \
 && install -d -o root -g 10000 -m 3775 /var/lib/newsroom/desks /var/lib/newsroom/desks/beats \
 && install -d -o 10002 -g 10000 -m 700 /var/lib/newsroom/stage-home \
 && install -d -o root -g root -m 700 /var/lib/newsroom/state \
 && install -d -o root -g root -m 755 /var/lib/newsroom-status /etc/newsroom-runner \
 && install -d -o root -g root -m 700 /run/newsroom-secrets

# Root, on purpose: switching to the two users needs SETUID and SETGID, and stopping their processes needs KILL.
# docker-compose.yml drops every other capability, sets no-new-privileges and a read-only root file system.
WORKDIR /var/lib/newsroom
HEALTHCHECK --interval=60s --timeout=15s --start-period=90s --retries=3 \
  CMD ["node", "/opt/newsroom/plugin/runner/linux/scheduler.mjs", "health"]
CMD ["node", "/opt/newsroom/plugin/runner/linux/scheduler.mjs", "daemon"]

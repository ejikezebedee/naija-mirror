// desk-lock.mjs - one runner per desk at a time, for the server runner (newsroom-run.mjs). The Linux counterpart of
// beat-lock.ps1 (branch feature/newsroom-beats), used for every desk, the main desk too.
//
// The lock is a file created with O_EXCL ("wx"), holding "<pid> <process start time>". It lives in the runner's own
// state folder (root-owned in the container), never in a desk folder, so an AI stage can neither delete nor fake it.
// A lock left by a runner that died is stale: its process is gone, or the pid now belongs to a process that started at
// another time (pid reuse). On Linux the start time is field 22 of /proc/<pid>/stat; elsewhere (tests on Windows) only
// "is the pid alive" is checked.
import fs from 'node:fs';
import path from 'node:path';

export function processStart(pid) {
  try {
    const stat = fs.readFileSync(`/proc/${pid}/stat`, 'utf8');
    // The command name (field 2) is in parentheses and may contain spaces; the fields after it are plain.
    const after = stat.slice(stat.lastIndexOf(')') + 2).split(' ');
    return after[19] ?? null; // field 22 overall = index 19 after the first two fields
  } catch {
    return null;
  }
}

export function alive(pid) {
  if (!Number.isInteger(pid) || pid <= 0) return false;
  try { process.kill(pid, 0); return true; } catch (e) { return e.code === 'EPERM'; }
}

// The pid of the live runner that wrote this lock text, or 0 when it is unreadable or stale.
export function holderOf(text) {
  const m = /^(\d{1,10})(?: (\d{1,20}))?$/.exec(String(text ?? '').trim());
  if (!m) return 0;
  const pid = Number(m[1]);
  if (!alive(pid)) return 0;
  if (m[2] && process.platform === 'linux') {
    const now = processStart(pid);
    if (now !== null && now !== m[2]) return 0;
  }
  return pid;
}

// The pid of the live runner holding this lock file, or 0 when it is missing, unreadable or stale.
export function holder(file) {
  let text;
  try { text = fs.readFileSync(file, 'utf8'); } catch { return 0; }
  return holderOf(text);
}

// Takes the lock. Returns true when this process now holds it, false when another live runner does. A stale lock is
// moved aside under this process's own name (rename is atomic, so of two runners that both found it stale only one
// moves it) and read again there: if what was moved is not the stale lock that was seen but a live runner's new lock
// (it was taken in between), it is put back and this runner does not take the lock. A plain unlink here could delete
// another runner's fresh lock, and then both would hold it.
export function acquire(file) {
  fs.mkdirSync(path.dirname(file), { recursive: true });
  const me = `${process.pid}${process.platform === 'linux' && processStart(process.pid) ? ' ' + processStart(process.pid) : ''}`;
  for (let attempt = 0; attempt < 3; attempt++) {
    try {
      const fd = fs.openSync(file, 'wx', 0o644);
      try { fs.writeSync(fd, me); } finally { fs.closeSync(fd); }
      return true;
    } catch (e) {
      if (e.code !== 'EEXIST') throw e;
      let seen;
      try { seen = fs.readFileSync(file, 'utf8'); } catch { continue; } // gone meanwhile: try again
      if (holderOf(seen) !== 0) return false;
      const aside = `${file}.stale-${process.pid}`;
      try { fs.renameSync(file, aside); } catch { continue; } // another runner moved it first
      let moved = '';
      try { moved = fs.readFileSync(aside, 'utf8'); } catch { /* gone */ }
      if (moved !== seen && holderOf(moved) !== 0) {
        try { fs.linkSync(aside, file); } catch { /* a third runner holds it now */ }
        try { fs.unlinkSync(aside); } catch { /* gone */ }
        return false;
      }
      try { fs.unlinkSync(aside); } catch { /* gone */ }
    }
  }
  return false;
}

// Releases the lock, only if this process holds it.
export function release(file) {
  try {
    const m = /^(\d+)/.exec(fs.readFileSync(file, 'utf8').trim());
    if (m && Number(m[1]) === process.pid) fs.unlinkSync(file);
  } catch { /* already gone */ }
}

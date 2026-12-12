#!/usr/bin/env node
// stage-folder.mjs - the AI stage's write folder run/<date>/<writeFolder>, opened before the stage and taken back right
// after it (security review of 2026-12-12). In the container it runs as the runner user (nmrunner), who owns desk/run
// and everything the runner made below it; without separate users runDesk calls it in its own process.
//
//   node stage-folder.mjs open <desk> <part>...   make the folder (one level at a time) and open it to the work group
//   node stage-folder.mjs seal <desk> <part>...   take it back: every file and folder in it becomes the runner user's
//                                                  own copy (files 0644, folders 0755), links and special files are
//                                                  removed, and the folder is closed again (0755)
//
// Why a copy: every AI stage runs as the same user (nmstage), so a file a stage wrote stays that user's, and the owner of
// a file may always change it, whatever the folder's mode. Closing the folder alone would leave every earlier stage's
// output (verify/<id>/ver-<id>.json, work/pkg-<id>.json ...) open to the next stage. After `seal` the stage user owns
// nothing in the folder any more, so no later stage (of this desk or another) can change it.
//
// Exit codes: 0 done; 2 bad use; 3 a folder on the way is a link, not a folder, or not the runner user's own; 4 an
// unexpected error; 5 the stage's output could not all be taken back (unreadable, or too much). Nothing is followed:
// every check uses lstat, files are opened O_NOFOLLOW (and O_NONBLOCK, so a FIFO cannot block it).
import fs from 'node:fs';
import path from 'node:path';

const C = fs.constants;
const NOFOLLOW = C.O_NOFOLLOW ?? 0;
const NONBLOCK = C.O_NONBLOCK ?? 0;
export const SEAL_LIMITS = { entries: 20000, bytes: 512 * 1024 * 1024, depth: 12 };

export class FolderError extends Error {
  constructor(code, message) { super(message); this.exitCode = code; }
}

const myUid = () => (typeof process.getuid === 'function' ? process.getuid() : null);

// The path desk/part/part/...: every part one plain name, every folder on the way a real folder of this user (lstat;
// mkdir never follows a link). Missing folders are made (0755) only when `make` is set.
function walkTo(desk, parts, { make }) {
  if (!desk || parts.length === 0) throw new FolderError(2, 'a desk and at least one folder name are needed');
  let d = desk;
  const me = myUid();
  for (const x of parts) {
    if (!x || x === '.' || x === '..' || /[\\/]/.test(x)) throw new FolderError(2, `bad folder name ${JSON.stringify(x)}`);
    d = path.join(d, x);
    let st;
    try { st = fs.lstatSync(d); } catch (e) {
      if (e.code !== 'ENOENT') throw new FolderError(4, `${d} cannot be checked (${e.code})`);
      if (!make) return null;
      fs.mkdirSync(d, 0o755);
      st = fs.lstatSync(d);
    }
    if (st.isSymbolicLink() || !st.isDirectory() || (me !== null && st.uid !== me)) {
      throw new FolderError(3, `${d} is ${st.isSymbolicLink() ? 'a symbolic link' : !st.isDirectory() ? 'not a folder' : `user ${st.uid}'s, not the runner user's`}`);
    }
  }
  return d;
}

// Opens the stage's write folder: the folder itself 0770, and what the runner user owns inside it (an earlier stage's
// output it took back, for example work/ before the revise stage) writable by the work group again (0770 / 0660).
export function openStageFolder(desk, parts) {
  const dir = walkTo(desk, parts, { make: true });
  fs.chmodSync(dir, 0o770);
  const me = myUid();
  let seen = 0;
  const walk = (d, depth) => {
    if (depth > SEAL_LIMITS.depth) return;
    for (const name of fs.readdirSync(d)) {
      if (++seen > SEAL_LIMITS.entries) throw new FolderError(5, `more than ${SEAL_LIMITS.entries} entries in ${dir}`);
      const p = path.join(d, name);
      const st = fs.lstatSync(p);
      if (st.isSymbolicLink() || (me !== null && st.uid !== me)) continue;
      if (st.isDirectory()) { fs.chmodSync(p, 0o770); walk(p, depth + 1); } else if (st.isFile()) fs.chmodSync(p, 0o660);
    }
  };
  walk(dir, 0);
  return dir;
}

// Reads one file of the stage without following a link and without blocking on a FIFO; null when it is not a plain file.
function readPlain(p, budget) {
  let fd;
  try { fd = fs.openSync(p, C.O_RDONLY | NOFOLLOW | NONBLOCK); } catch (e) {
    if (e.code === 'ELOOP' || e.code === 'ENXIO') return null;
    throw new FolderError(5, `${p} cannot be read by the runner user (${e.code})`);
  }
  try {
    const st = fs.fstatSync(fd);
    if (!st.isFile()) return null;
    if (st.size > budget.bytes) throw new FolderError(5, `the stage wrote more than ${SEAL_LIMITS.bytes} bytes`);
    const data = fs.readFileSync(fd);
    budget.bytes -= data.length;
    if (budget.bytes < 0) throw new FolderError(5, `the stage wrote more than ${SEAL_LIMITS.bytes} bytes`);
    return data;
  } finally { fs.closeSync(fd); }
}

// Moves the contents of `src` (the stage's) into `dst` (a new, empty folder of this user) as this user's own copies,
// removing each entry from src as it goes. Links, FIFOs, sockets and devices are dropped and named in `dropped`.
function takeBack(src, dst, rel, out, budget, depth) {
  if (depth > SEAL_LIMITS.depth) throw new FolderError(5, `folders nested deeper than ${SEAL_LIMITS.depth} levels`);
  let names;
  try { names = fs.readdirSync(src); } catch (e) { throw new FolderError(5, `${src} cannot be listed by the runner user (${e.code})`); }
  for (const name of names) {
    if (++out.entries > SEAL_LIMITS.entries) throw new FolderError(5, `more than ${SEAL_LIMITS.entries} entries`);
    const from = path.join(src, name);
    const to = path.join(dst, name);
    const st = fs.lstatSync(from);
    if (st.isDirectory()) {
      fs.mkdirSync(to, 0o755);
      takeBack(from, to, path.join(rel, name), out, budget, depth + 1);
      fs.chmodSync(to, 0o755);
      fs.rmdirSync(from);
      continue;
    }
    const data = st.isFile() ? readPlain(from, budget) : null;
    if (data === null) {
      out.dropped.push(path.join(rel, name));
      // A link is removed itself, never what it points to (a folder link on Windows is a junction: rmdir).
      try { fs.unlinkSync(from); } catch (e) { if (e.code === 'EPERM' || e.code === 'EISDIR') fs.rmdirSync(from); else throw e; }
      continue;
    }
    const fd = fs.openSync(to, C.O_WRONLY | C.O_CREAT | C.O_EXCL | NOFOLLOW, 0o644);
    try { fs.writeSync(fd, data); } finally { fs.closeSync(fd); }
    fs.chmodSync(to, 0o644);
    fs.unlinkSync(from);
    out.files++;
  }
}

// Takes the stage's write folder back after the stage ended: the folder is renamed aside (in its parent, the runner
// user's own folder), made again by this user, and every file copied into it; the old folder is then removed. A
// missing folder is nothing to do.
export function sealStageFolder(desk, parts) {
  const dir = walkTo(desk, parts, { make: false });
  const out = { files: 0, entries: 0, dropped: [] };
  if (dir === null) return out;
  const aside = path.join(path.dirname(dir), `.nm-seal-${process.pid}-${Date.now()}`);
  fs.renameSync(dir, aside);
  fs.mkdirSync(dir, 0o755);
  takeBack(aside, dir, '', out, { bytes: SEAL_LIMITS.bytes }, 0);
  fs.rmdirSync(aside);
  fs.chmodSync(dir, 0o755);
  return out;
}

export function main(argv = process.argv.slice(2)) {
  const [what, desk, ...parts] = argv;
  try {
    if (what === 'open') { openStageFolder(desk, parts); return 0; }
    if (what === 'seal') {
      const r = sealStageFolder(desk, parts);
      process.stdout.write(`${JSON.stringify({ files: r.files, dropped: r.dropped.slice(0, 20) })}\n`);
      return 0;
    }
    process.stderr.write('usage: stage-folder.mjs open|seal <desk> <part>...\n');
    return 2;
  } catch (e) {
    process.stderr.write(`stage folder: ${String(e?.message ?? e).replace(/[\u0000-\u001f]+/g, ' ').slice(0, 300)}\n`);
    return e instanceof FolderError ? e.exitCode : 4;
  }
}

if (process.argv[1] && /stage-folder\.mjs$/.test(process.argv[1])) process.exitCode = main();

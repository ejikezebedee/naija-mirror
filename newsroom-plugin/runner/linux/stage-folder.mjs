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
// unexpected error; 5 the stage's output could not all be taken back (unreadable, or too much); 6 the stage's folder
// changed while it was being taken back (a folder replaced by a link or by another folder, an entry removed, or a new
// one appearing): some process of the stage user is still alive, and nothing more is done.
//
// Race-safe walk (security review of 2026-12-12, TOCTOU finding): the orchestrator stops every process of the stage
// user before it calls `seal` (newsroom-run.mjs stopStageUser), and this walk does not rely on that alone. Nothing is
// ever followed: every folder is opened O_DIRECTORY|O_NOFOLLOW and its fstat (device and inode) must equal the lstat
// that chose it; on Linux every later name is then looked up in that opened folder itself, through /proc/self/fd/<fd>,
// so a folder swapped for a link after the check changes nothing (Node has no openat/unlinkat; /proc/self/fd gives the
// same effect). Files are opened O_NOFOLLOW|O_NONBLOCK and must be the file lstat saw. Right before each unlink or rmdir
// the entry is checked again (same device and inode); after each folder is emptied it is listed again and must be
// empty. Where /proc/self/fd is missing (Windows, development only) the folder's own path is checked again (lstat,
// device and inode) before each use.
import fs from 'node:fs';
import path from 'node:path';

const C = fs.constants;
const NOFOLLOW = C.O_NOFOLLOW ?? 0;
const NONBLOCK = C.O_NONBLOCK ?? 0;
const DIRECTORY = C.O_DIRECTORY ?? 0;
export const SEAL_LIMITS = { entries: 20000, bytes: 512 * 1024 * 1024, depth: 12 };

export class FolderError extends Error {
  constructor(code, message) { super(message); this.exitCode = code; }
}

const myUid = () => (typeof process.getuid === 'function' ? process.getuid() : null);
// Folders are opened and used by descriptor only where /proc/self/fd resolves names inside the opened folder (Linux).
export const BY_DESCRIPTOR = process.platform === 'linux' && DIRECTORY !== 0 && (() => {
  try { return fs.statSync('/proc/self/fd').isDirectory(); } catch { return false; }
})();

const lst = (p) => fs.lstatSync(p, { bigint: true });
const sameNode = (a, b) => a.dev === b.dev && a.ino === b.ino;
// The same file, not only the same inode number: a file removed and made again can get its number back at once, so
// for anything but a folder (whose number cannot be reused while the walk holds it open) size and change times count.
const sameEntry = (a, b) => sameNode(a, b) && (a.isDirectory() || (a.size === b.size && a.ctimeNs === b.ctimeNs && a.mtimeNs === b.mtimeNs));
const changed = (what, why) => new FolderError(6, `${what || 'the stage folder'} changed while it was taken back (${why}): a process of the stage user may still be running`);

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

// Opens folder `p` without following a link. With `expect` (the lstat that chose it) it must be that very folder.
// Returns { fd, base, st, shown }: names inside it are used as path.join(base, name).
function openDir(p, shown, expect = null) {
  if (!BY_DESCRIPTOR) {
    let st;
    try { st = lst(p); } catch (e) { throw changed(shown, `it is gone (${e.code})`); }
    if (st.isSymbolicLink() || !st.isDirectory()) throw changed(shown, 'it is no longer a folder');
    if (expect && !sameNode(st, expect)) throw changed(shown, 'another folder is in its place');
    return { fd: null, base: p, st, shown };
  }
  let fd;
  try { fd = fs.openSync(p, C.O_RDONLY | DIRECTORY | NOFOLLOW | NONBLOCK); } catch (e) {
    if (e.code === 'ELOOP' || e.code === 'ENOTDIR' || e.code === 'ENOENT') throw changed(shown, `it is no longer a folder (${e.code})`);
    throw new FolderError(5, `${shown || 'the stage folder'} cannot be opened by the runner user (${e.code})`);
  }
  const st = fs.fstatSync(fd, { bigint: true });
  if (!st.isDirectory() || (expect && !sameNode(st, expect))) { fs.closeSync(fd); throw changed(shown, 'another folder is in its place'); }
  return { fd, base: `/proc/self/fd/${fd}`, st, shown };
}
const closeDir = (d) => { if (d && d.fd !== null) { try { fs.closeSync(d.fd); } catch { /* closed */ } } };

// Before a name inside `dir` is used: without descriptors, dir's own path must still be the folder that was opened.
function stillThere(dir) {
  if (dir.fd !== null) return;
  let st;
  try { st = lst(dir.base); } catch (e) { throw changed(dir.shown, `it is gone (${e.code})`); }
  if (st.isSymbolicLink() || !st.isDirectory() || !sameNode(st, dir.st)) throw changed(dir.shown, 'a link or another folder is in its place');
}

// Entry `name` of `dir` is still the node `expect` (lstat, never followed): checked right before it is removed.
function entryIs(dir, name, expect, shown) {
  stillThere(dir);
  let st;
  try { st = lst(path.join(dir.base, name)); } catch (e) { throw changed(shown, `it was removed (${e.code})`); }
  if (!sameEntry(st, expect)) throw changed(shown, 'something else is in its place');
}

// Removes entry `name` of `dir` (checked by entryIs just before): unlink for a file, a link or a special file (never
// what a link points to; a folder link on Windows is a junction: rmdir), rmdir for an emptied folder. If it fails
// because the entry is not what it was (gone, now a link, now a folder, no longer empty), the folder changed.
function removeEntry(dir, name, isDir, shown) {
  const p = path.join(dir.base, name);
  try {
    if (isDir) fs.rmdirSync(p);
    else {
      try { fs.unlinkSync(p); } catch (e) { if (process.platform === 'win32' && (e.code === 'EPERM' || e.code === 'EISDIR')) fs.rmdirSync(p); else throw e; }
    }
  } catch (e) {
    if (['ENOENT', 'ENOTDIR', 'ENOTEMPTY', 'EEXIST', 'EISDIR', 'EPERM'].includes(e.code)) throw changed(shown, `it could not be removed as checked (${e.code})`);
    throw e;
  }
}

const fchmodDir = (d, mode) => { if (d.fd !== null) fs.fchmodSync(d.fd, mode); else { stillThere(d); fs.chmodSync(d.base, mode); } };

// Opens the stage's write folder: the folder itself 0770, and what the runner user owns inside it (an earlier stage's
// output it took back, for example work/ before the revise stage) writable by the work group again (0770 / 0660).
// Modes are set through a descriptor opened without following links (fchmod), so a link is never followed; the top
// folder is opened last.
export function openStageFolder(desk, parts) {
  const dir = walkTo(desk, parts, { make: true });
  const me = myUid();
  let seen = 0;
  const walk = (d, depth) => {
    if (depth > SEAL_LIMITS.depth) return;
    stillThere(d);
    for (const name of fs.readdirSync(d.base)) {
      if (++seen > SEAL_LIMITS.entries) throw new FolderError(5, `more than ${SEAL_LIMITS.entries} entries in ${dir}`);
      const p = path.join(d.base, name);
      const shown = path.join(d.shown, name);
      stillThere(d);
      const st = lst(p);
      if (st.isSymbolicLink() || (me !== null && Number(st.uid) !== me)) continue;
      if (st.isDirectory()) {
        const child = openDir(p, shown, st);
        try { walk(child, depth + 1); fchmodDir(child, 0o770); } finally { closeDir(child); }
      } else if (st.isFile()) {
        if (!BY_DESCRIPTOR) { fs.chmodSync(p, 0o660); continue; }
        const fd = fs.openSync(p, C.O_RDONLY | NOFOLLOW | NONBLOCK);
        try {
          if (!sameNode(fs.fstatSync(fd, { bigint: true }), st)) throw changed(shown, 'something else is in its place');
          fs.fchmodSync(fd, 0o660);
        } finally { fs.closeSync(fd); }
      }
    }
  };
  const top = openDir(dir, '', lst(dir));
  try { walk(top, 0); fchmodDir(top, 0o770); } finally { closeDir(top); }
  return dir;
}

// Reads file `name` of folder `dir` without following a link and without blocking on a FIFO. It must be the very file
// lstat saw (`expect`).
function readPlain(dir, name, expect, budget, shown) {
  stillThere(dir);
  let fd;
  try { fd = fs.openSync(path.join(dir.base, name), C.O_RDONLY | NOFOLLOW | NONBLOCK); } catch (e) {
    if (e.code === 'ELOOP' || e.code === 'ENOENT' || e.code === 'ENXIO') throw changed(shown, `it is no longer that file (${e.code})`);
    throw new FolderError(5, `${shown} cannot be read by the runner user (${e.code})`);
  }
  try {
    const st = fs.fstatSync(fd, { bigint: true });
    if (!st.isFile() || !sameEntry(st, expect)) throw changed(shown, 'something else is in its place');
    if (Number(st.size) > budget.bytes) throw new FolderError(5, `the stage wrote more than ${SEAL_LIMITS.bytes} bytes`);
    const data = fs.readFileSync(fd);
    budget.bytes -= data.length;
    if (budget.bytes < 0) throw new FolderError(5, `the stage wrote more than ${SEAL_LIMITS.bytes} bytes`);
    return data;
  } finally { fs.closeSync(fd); }
}

// Moves the contents of `src` (the stage's folder, opened) into `dst` (a new, empty folder of this user, opened) as this
// user's own copies, removing each entry from src as it goes. Links, FIFOs, sockets and devices are dropped (removed
// themselves, never followed) and named in `dropped`. `hook(step, info)` lets the tests change the folder between two
// steps, as a still-running process could.
function takeBack(src, dst, rel, out, budget, depth, hook) {
  if (depth > SEAL_LIMITS.depth) throw new FolderError(5, `folders nested deeper than ${SEAL_LIMITS.depth} levels`);
  const me = myUid();
  let names;
  stillThere(src);
  try { names = fs.readdirSync(src.base); } catch (e) { throw new FolderError(5, `${rel || 'the stage folder'} cannot be listed by the runner user (${e.code})`); }
  for (const name of names) {
    if (++out.entries > SEAL_LIMITS.entries) throw new FolderError(5, `more than ${SEAL_LIMITS.entries} entries`);
    const shown = path.join(rel, name);
    const from = path.join(src.base, name);
    const to = path.join(dst.base, name);
    stillThere(src);
    let st;
    try { st = lst(from); } catch (e) { throw changed(shown, `it was removed (${e.code})`); }
    hook?.('checked', { dir: src, name, shown, st });
    if (st.isDirectory()) {
      const child = openDir(from, shown, st);
      try {
        stillThere(dst);
        fs.mkdirSync(to, 0o755);
        const copy = openDir(to, shown);
        try {
          if (me !== null && Number(copy.st.uid) !== me) throw new FolderError(3, `${shown}: the new folder is not the runner user's`);
          takeBack(child, copy, shown, out, budget, depth + 1, hook);
          fchmodDir(copy, 0o755);
        } finally { closeDir(copy); }
        hook?.('before-remove', { dir: src, name, shown, st });
        entryIs(src, name, child.st, shown);
        removeEntry(src, name, true, shown); // only an empty folder; never follows a link
      } finally { closeDir(child); }
      continue;
    }
    if (st.isFile()) {
      const data = readPlain(src, name, st, budget, shown);
      stillThere(dst);
      const fd = fs.openSync(to, C.O_WRONLY | C.O_CREAT | C.O_EXCL | NOFOLLOW, 0o644);
      try { fs.writeSync(fd, data); fs.fchmodSync(fd, 0o644); } finally { fs.closeSync(fd); }
      hook?.('before-remove', { dir: src, name, shown, st });
      entryIs(src, name, st, shown);
      removeEntry(src, name, false, shown);
      out.files++;
      continue;
    }
    out.dropped.push(shown);
    hook?.('before-remove', { dir: src, name, shown, st });
    entryIs(src, name, st, shown);
    removeEntry(src, name, false, shown); // the link itself, never what it points to
  }
  // Listed again: an entry that appeared meanwhile means a process is still writing here.
  stillThere(src);
  const left = fs.readdirSync(src.base);
  if (left.length > 0) throw changed(rel, `${left.length} new entr${left.length === 1 ? 'y' : 'ies'} appeared`);
}

// Takes the stage's write folder back after the stage ended: the folder is renamed aside (in its parent, the runner
// user's own folder, which the stage cannot write), made again by this user, and every file copied into it; the old
// folder is then removed. A missing folder is nothing to do. `hook` is for the tests only.
export function sealStageFolder(desk, parts, { hook } = {}) {
  const dir = walkTo(desk, parts, { make: false });
  const out = { files: 0, entries: 0, dropped: [] };
  if (dir === null) return out;
  const before = lst(dir);
  const aside = path.join(path.dirname(dir), `.nm-seal-${process.pid}-${Date.now()}`);
  fs.renameSync(dir, aside);
  const src = openDir(aside, '', before);
  try {
    fs.mkdirSync(dir, 0o755);
    const dst = openDir(dir, '');
    try {
      takeBack(src, dst, '', out, { bytes: SEAL_LIMITS.bytes }, 0, hook);
      fchmodDir(dst, 0o755);
    } finally { closeDir(dst); }
    let now;
    try { now = lst(aside); } catch (e) { throw changed('', `it is gone (${e.code})`); }
    if (!sameNode(now, src.st)) throw changed('', 'another folder is in its place');
    try { fs.rmdirSync(aside); } catch (e) {
      if (e.code === 'ENOTEMPTY' || e.code === 'EEXIST' || e.code === 'ENOENT') throw changed('', `it could not be removed as checked (${e.code})`);
      throw e;
    }
  } finally { closeDir(src); }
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

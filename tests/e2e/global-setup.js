// @ts-check
/**
 * Signs in once as the throw-away e2e advertiser (database/seeders/E2eAdvertiserSeeder.php) and saves the session for
 * advertiser.spec.js, and once as the office of the pretend shop (E2eShopSeeder) for shop.spec.js. Skipped when a seeder has
 * not been run. One sign-in each: a one-time code cannot be used twice.
 */
const { chromium } = require('@playwright/test');
const crypto = require('crypto');
const fs = require('fs');
const net = require('net');
const path = require('path');

const STATE = path.join(__dirname, '.auth', 'advertiser.json');
const OFFICE = path.join(__dirname, '.auth', 'office.json');
const MAIL = path.join(__dirname, '.auth', 'mail');
const SHOP = path.join(__dirname, '..', '..', 'storage', 'framework', 'testing', 'e2e-shop.json');

function base32Decode(input) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const char of input.replace(/=+$/, '').toUpperCase()) {
    const value = alphabet.indexOf(char);
    if (value < 0) continue;
    bits += value.toString(2).padStart(5, '0');
  }
  const bytes = [];
  for (let i = 0; i + 8 <= bits.length; i += 8) bytes.push(parseInt(bits.slice(i, i + 8), 2));
  return Buffer.from(bytes);
}

/** RFC 6238 code (SHA-1, 30 s, 6 digits), as App\Services\Security\Totp computes it. */
function totp(secret, timestamp = Date.now()) {
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(timestamp / 1000 / 30)));
  const hash = crypto.createHmac('sha1', base32Decode(secret)).update(counter).digest();
  const offset = hash[19] & 0x0f;
  const binary = ((hash[offset] & 0x7f) << 24) | (hash[offset + 1] << 16) | (hash[offset + 2] << 8) | hash[offset + 3];
  return String(binary % 1000000).padStart(6, '0');
}

/** One sign-in on the staff page; the session is kept in a file for the checks. */
async function signIn(baseURL, { email, password, totp_secret: secret }, opens, state) {
  const browser = await chromium.launch({ channel: process.env.E2E_CHANNEL || undefined });
  const page = await browser.newPage({ baseURL });
  await page.goto('/login');
  await page.fill('input[name="email"]', email);
  await page.fill('input[name="password"]', password);
  await page.click('form[action$="/login"] button.primary');
  await page.waitForURL(/\/login\/verify$/);
  await page.fill('input[name="code"]', totp(secret));
  await page.click('form[action$="/login/verify"] button.primary');
  await page.waitForURL(opens);
  fs.mkdirSync(path.dirname(state), { recursive: true });
  await page.context().storageState({ path: state });
  await browser.close();
}

/**
 * A mailbox for the checks: the site under test sends its emails here (MAIL_MAILER=smtp, MAIL_PORT=E2E_MAIL_PORT) and each is
 * kept in .auth/mail as it came, named after who gets it. Nothing leaves this computer.
 */
function mailbox(port) {
  fs.rmSync(MAIL, { recursive: true, force: true });
  fs.mkdirSync(MAIL, { recursive: true });
  const server = net.createServer((socket) => {
    let text = '', to = [], inside = false;
    const say = (line) => socket.write(line + '\r\n');
    socket.on('error', () => {});
    socket.on('data', (data) => {
      text += data;
      for (;;) {
        const end = text.indexOf(inside ? '\r\n.\r\n' : '\r\n');
        if (end < 0) return;
        const said = text.slice(0, end);
        text = text.slice(end + (inside ? 5 : 2));
        if (inside) {
          for (const one of to) fs.appendFileSync(path.join(MAIL, one.replace(/[^a-z0-9@.-]/gi, '_') + '.txt'), said + '\n');
          [to, inside] = [[], false];
          say('250 kept');
        } else if (/^RCPT TO:/i.test(said)) { to.push((said.match(/<([^>]*)>/) || [])[1] || 'nobody'); say('250 ok'); }
        else if (/^DATA/i.test(said)) { inside = true; say('354 go on'); }
        else if (/^QUIT/i.test(said)) { say('221 bye'); socket.end(); return; }
        else say('250 ok');
      }
    });
    say('220 mailbox of the checks');
  });
  return new Promise((resolve, reject) => server.once('error', reject).listen(port, '127.0.0.1', () => resolve(server)));
}

module.exports = async (config) => {
  const baseURL = config.projects[0].use.baseURL;
  const server = process.env.E2E_MAIL_PORT ? await mailbox(Number(process.env.E2E_MAIL_PORT)) : null;
  for (const [file, opens, state] of [[process.env.E2E_ADVERTISER_FILE, /\/advertiser$/, STATE], [SHOP, /\/admin$/, OFFICE]]) {
    if (fs.existsSync(state)) fs.unlinkSync(state);
    if (file && fs.existsSync(file)) await signIn(baseURL, JSON.parse(fs.readFileSync(file, 'utf8')), opens, state);
  }
  return () => server?.close();
};

Object.assign(module.exports, { STATE, OFFICE, SHOP, MAIL });

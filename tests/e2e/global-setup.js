// @ts-check
/**
 * Signs in once as the throw-away e2e advertiser (database/seeders/E2eAdvertiserSeeder.php) and saves the session for
 * advertiser.spec.js. Skipped when the seeder has not been run (E2E_ADVERTISER_FILE missing). One sign-in only: a
 * one-time code cannot be used twice.
 */
const { chromium } = require('@playwright/test');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const STATE = path.join(__dirname, '.auth', 'advertiser.json');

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

module.exports = async (config) => {
  const file = process.env.E2E_ADVERTISER_FILE;
  if (fs.existsSync(STATE)) fs.unlinkSync(STATE);
  if (!file || !fs.existsSync(file)) return;
  const { email, password, totp_secret: secret } = JSON.parse(fs.readFileSync(file, 'utf8'));
  const baseURL = config.projects[0].use.baseURL;
  const browser = await chromium.launch({ channel: process.env.E2E_CHANNEL || undefined });
  const page = await browser.newPage({ baseURL });
  await page.goto('/login');
  await page.fill('input[name="email"]', email);
  await page.fill('input[name="password"]', password);
  await page.click('form[action$="/login"] button.primary');
  await page.waitForURL(/\/login\/verify$/);
  await page.fill('input[name="code"]', totp(secret));
  await page.click('form[action$="/login/verify"] button.primary');
  await page.waitForURL(/\/advertiser$/);
  fs.mkdirSync(path.dirname(STATE), { recursive: true });
  await page.context().storageState({ path: STATE });
  await browser.close();
};

module.exports.STATE = STATE;

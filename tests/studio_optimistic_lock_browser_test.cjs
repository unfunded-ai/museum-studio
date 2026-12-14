const fs = require('fs');
const path = require('path');
const root = path.resolve(__dirname, '..');
const record = fs.readFileSync(path.join(root, 'public', 'app', 'record.php'), 'utf8');
const settings = fs.readFileSync(path.join(root, 'public', 'app', 'settings_approved.php'), 'utf8');
const bootstrap = fs.readFileSync(path.join(root, 'public', 'app', 'bootstrap.php'), 'utf8');
const lock = fs.readFileSync(path.join(root, 'public', 'app', 'optimistic_lock.php'), 'utf8');
const index = fs.readFileSync(path.join(root, 'public', 'index.php'), 'utf8');
function check(value, message) { if (!value) throw new Error(message); }
check(bootstrap.includes('name="artwork_version"') && record.includes('studio_artwork_form_version'), 'Artwork forms do not carry their loaded version.');
check(settings.includes('name="settings_revision"') && settings.includes('__settings_revision'), 'Settings does not carry a shared revision.');
check(lock.includes('Another tab changed this work') && lock.includes('Another tab changed Settings'), 'The stale-save explanation is missing.');
check(record.includes('optimistic_claim_artwork') && settings.includes('optimistic_claim_settings'), 'Save handlers do not claim submitted versions.');
check(index.includes('name="artwork_version"') && index.includes("optimistic_expected_version($input, 'artwork_version')"), 'The primary artwork edit screen does not reject a stale save.');
check(lock.includes('GET_LOCK') && lock.includes('RELEASE_LOCK'), 'Concurrent saves are not serialized for the lifetime of the request.');
console.log('Studio stale-edit browser contract passed.');

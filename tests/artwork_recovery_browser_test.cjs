const fs = require('fs');
const path = require('path');
const root = path.resolve(__dirname, '..');
const index = fs.readFileSync(path.join(root, 'public', 'index.php'), 'utf8');
const artworks = fs.readFileSync(path.join(root, 'public', 'app', 'artworks.php'), 'utf8');
const recovery = fs.readFileSync(path.join(root, 'public', 'app', 'recently_deleted.php'), 'utf8');

function check(value, message) { if (!value) throw new Error(message); }

check(index.includes("$page === 'recently-deleted'") && index.includes('render_recently_deleted'), 'The recovery folder route is missing.');
const sidebarRecoveryItem = "['Recently deleted', 'trash', 'recently-deleted', url('recently-deleted')]";
check(!index.includes(sidebarRecoveryItem), 'Recently deleted must not remain in the primary artwork navigation.');
const utilityRecoveryItem = '<a href="<?= h(url(\'recently-deleted\')) ?>" class="nav-item<?= $activePage === \'recently-deleted\' ? \' is-active\' : \'\' ?>"><?= icon(\'trash\') ?><span>Recently deleted</span></a>';
check(index.split(utilityRecoveryItem).length - 1 === 2, 'Recently deleted must be a utility item beneath Settings for both Studio account views.');
check((index.match(/<span>Settings<\/span><\/a>\s*<a href="<\?= h\(url\('recently-deleted'\)\) \?>"/g) || []).length === 2, 'Recently deleted must appear directly after Settings in both lower utility groups.');
check(!index.includes('<a class="button button--secondary" href="<?=h(url(\'recently-deleted\'))?>">Recently deleted</a>'), 'The old small Recently deleted heading link must not remain as a duplicate.');
check(recovery.includes("render_app_start($user, 'Recently deleted', 'recently-deleted')"), 'The recovery page must highlight its own permanent sidebar item.');
check(index.includes("$mobileRoute === 'recently-deleted' ? 'artworks'"), 'The phone tab bar must keep Your works highlighted while the recovery folder is open.');
check(artworks.includes('delete_purge_after') && artworks.includes("availability_status='not_for_sale'") && artworks.includes('public_site_visible=0'), 'Removing a work does not close and retain it safely.');
check(recovery.includes('Restore') && !recovery.includes('Empty folder') && !recovery.includes('Delete forever'), 'The recovery screen must offer Restore without early permanent deletion.');
check(recovery.includes("record_status='draft'") && recovery.includes('public_site_visible=0'), 'Restored works are not forced back to a private draft.');

console.log('Artwork recovery browser contract passed.');

// Browser tests against the dev stack (dev/setup.sh), as the "editor" user, with the installed Chrome.
//   cd dev/ui && npm install && node ui.mjs
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const shots = path.join( here, '..', 'screenshots' );
mkdirSync( shots, { recursive: true } );
const SITE = 'http://localhost:8095';

function wp( ...args ) {
	return execFileSync( 'docker', [ 'compose', '-f', path.join( here, '..', 'docker-compose.yml' ), 'run', '--rm', '-T', 'cli', 'wp', ...args ], { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim();
}
function php( code ) {
	return wp( 'eval', code );
}

let pass = 0;
const fails = [];
function check( label, ok, detail = '' ) {
	if ( ok ) {
		pass++;
	} else {
		fails.push( label );
		console.log( `FAIL: ${ label }${ detail ? ' — ' + detail : '' }` );
	}
}

// Fresh content and no welcome guide.
php( `
	$e = get_user_by( 'login', 'editor' );
	update_user_meta( $e->ID, 'wp_persisted_preferences', array( 'core/edit-post' => array( 'welcomeGuide' => false ), 'core' => array( 'isComplementaryAreaVisible' => true ), '_modified' => gmdate( 'c' ) ) );
	foreach ( get_posts( array( 'post_type' => array( 'post', 'news' ), 'post_status' => 'any', 'numberposts' => -1, 's' => 'UI test' ) ) as $p ) wp_delete_post( $p->ID, true );
` );
const postId = wp( 'post', 'create', '--post_title=UI test post', '--post_status=draft', '--post_author=2', '--porcelain' );
const newsId = wp( 'post', 'create', '--post_type=news', '--post_title=UI test news', '--post_status=publish', '--post_author=2', '--porcelain' );
const meta = ( id ) => JSON.parse( php( `echo wp_json_encode( array( 'until' => (int) get_post_meta( ${ id }, '_sticky_until', true ), 'rule' => get_post_meta( ${ id }, '_sticky_until_rule', true ), 'sticky' => in_array( ${ id }, (array) get_option( 'sticky_posts' ) ), 'now' => time(), 'status' => get_post_status( ${ id } ), 'date' => get_post_field( 'post_date', ${ id } ), 'local' => current_time( 'mysql' ) ) );` ) );

const browser = await chromium.launch( { channel: 'chrome', headless: true } );
const page = await browser.newPage( { viewport: { width: 1440, height: 1000 } } );
const errors = [];
page.on( 'pageerror', ( e ) => errors.push( e.message ) );
page.on( 'console', ( m ) => {
	if ( m.type() === 'error' && ! /favicon|Failed to load resource|Permissions policy violation: unload/.test( m.text() ) ) {
		errors.push( m.text() );
	}
} );

await page.goto( `${ SITE }/wp-login.php` );
await page.fill( '#user_login', 'editor' );
await page.fill( '#user_pass', 'editor' );
await page.click( '#wp-submit' );
await page.waitForURL( /wp-admin/ );

// ------------------------------------------------------------ Block editor, draft.
async function openPanel( id ) {
	await page.goto( `${ SITE }/wp-admin/post.php?post=${ id }&action=edit` );
	const canvas = page.locator( '.editor-post-title, iframe[name="editor-canvas"]' ).first();
	await canvas.waitFor( { timeout: 30000 } );
	const tab = page.getByRole( 'tab', { name: /^(Post|News)$/ } );
	if ( await tab.count() ) {
		await tab.first().click();
	}
	const panel = page.locator( '.sticky-until-panel' );
	await panel.waitFor( { timeout: 15000 } );
	const toggle = panel.locator( '.components-panel__body-toggle' );
	if ( ( await toggle.getAttribute( 'aria-expanded' ) ) === 'false' ) {
		await toggle.click();
	}
	return panel;
}

let panel = await openPanel( postId );
check( 'panel shows on a post', await panel.isVisible() );
await panel.getByLabel( 'Sticky', { exact: true } ).check();
await panel.getByLabel( 'Unstick automatically' ).selectOption( 'hours' );
await panel.getByRole( 'button', { name: '18 h' } ).click();
const helpDraft = await panel.locator( 'p.components-base-control__help' ).last().textContent();
check( 'draft help says after publishing', /18 hours after it is published/.test( helpDraft ), helpDraft );
await panel.screenshot( { path: path.join( shots, 'editor-draft.png' ) } );

await page.getByRole( 'button', { name: 'Save draft' } ).click();
await page.getByRole( 'button', { name: /Saved/ } ).first().waitFor( { timeout: 15000 } );
let m = meta( postId );
check( 'draft saved sticky', m.sticky );
check( 'draft rule waits', m.rule && m.rule.mode === 'hours' && Number( m.rule.hours ) === 18, JSON.stringify( m ) );
check( 'draft clock not started', m.until === 0 );

// Publish.
await page.getByRole( 'button', { name: 'Publish', exact: true } ).first().click();
const confirm = page.locator( '.editor-post-publish-panel__header-publish-button button' );
await confirm.waitFor( { timeout: 10000 } );
await confirm.click();
await page.locator( '.post-publish-panel__postpublish' ).waitFor( { timeout: 20000 } );
m = meta( postId );
check( 'clock starts at publish', Math.abs( m.until - ( m.now + 18 * 3600 ) ) < 30, JSON.stringify( m ) );

// Reload: the running clock.
panel = await openPanel( postId );
const modeValue = await panel.getByLabel( 'Unstick automatically' ).inputValue();
check( 'reload shows keep', modeValue === 'keep', modeValue );
const helpLive = await panel.locator( 'p.components-base-control__help' ).last().textContent();
check( 'reload help says when', /Unsticks .*\(in 1[78] h/.test( helpLive ), helpLive );
await panel.screenshot( { path: path.join( shots, 'editor-running.png' ) } );

// Change to a time on the live post.
await panel.getByLabel( 'Unstick automatically' ).selectOption( 'time' );
await panel.getByLabel( 'Time (site time)' ).fill( '23:00' );
const helpTime = await panel.locator( 'p.components-base-control__help' ).last().textContent();
check( 'time help gives the moment', /Unsticks (today|\w{3} \w{3} \d+), 11:00 pm\./.test( helpTime ), helpTime );
await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
await page.waitForTimeout( 2500 );
m = meta( postId );
const expected23 = Number( php( `echo Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:00' ), time() );` ) );
check( 'time saved', Math.abs( m.until - expected23 ) < 5, JSON.stringify( m ) + ' vs ' + expected23 );

// Unstick in the panel removes the timing.
await panel.getByLabel( 'Sticky', { exact: true } ).uncheck();
await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
await page.waitForTimeout( 2500 );
m = meta( postId );
check( 'unstick in editor', ! m.sticky && m.until === 0, JSON.stringify( m ) );

// ------------------------------------------------------------ Block editor, custom type.
panel = await openPanel( newsId );
await panel.getByLabel( 'Sticky', { exact: true } ).check();
await panel.getByLabel( 'Unstick automatically' ).selectOption( 'hours' );
await panel.getByLabel( 'Hours' ).fill( '5' );
await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
await page.waitForTimeout( 2500 );
m = meta( newsId );
check( 'news sticky from editor', m.sticky && Math.abs( m.until - ( m.now + 5 * 3600 ) ) < 30, JSON.stringify( m ) );

// ------------------------------------------------------------ Classic editor (as for Elementor-built posts).
const classicId = wp( 'post', 'create', '--post_title=UI test classic', '--post_status=draft', '--post_author=2', '--porcelain' );
wp( 'post', 'meta', 'update', classicId, '_dev_classic', '1' );
await page.goto( `${ SITE }/wp-admin/post.php?post=${ classicId }&action=edit` );
const crow = page.locator( '.misc-pub-sticky-until' );
await crow.waitFor();
check( 'classic: row says No', ( await crow.locator( '.sticky-until-display' ).textContent() ).trim() === 'No' );
check( 'classic: fields closed', ! ( await page.locator( '#sticky-until-fields' ).isVisible() ) );
await crow.locator( '.edit-sticky-until' ).click();
await page.locator( '#sticky-until-fields' ).waitFor( { state: 'visible' } );
check( 'classic: when hidden until sticky', ! ( await page.locator( '#sticky-until-mode' ).isVisible() ) );
await page.locator( '#sticky-until-fields .sticky-until-sticky' ).check();
check( 'classic: mirrors WordPress checkbox', await page.locator( '#sticky' ).isChecked() );
check( 'classic: visibility label follows', ( await page.locator( '#post-visibility-display' ).textContent() ).trim() === 'Public, Sticky' );
await page.locator( '#sticky-until-mode' ).selectOption( 'hours' );
await page.locator( '#sticky-until-fields .sticky-until-preset[data-hours="18"]' ).click();
check( 'classic: preset fills hours', ( await page.locator( '#sticky-until-hours' ).inputValue() ) === '18' );
await page.locator( '#submitdiv' ).screenshot( { path: path.join( shots, 'classic-open.png' ) } );
await page.locator( '#sticky-until-fields .save-sticky-until' ).click();
const ctext = ( await crow.locator( '.sticky-until-display' ).textContent() ).trim();
check( 'classic: OK shows pending text', ctext === '18 hours (on update)', ctext );
await page.locator( '#publish' ).click();
await page.waitForURL( /message=6/, { timeout: 30000 } );
m = meta( classicId );
check( 'classic: publish starts 18 h', m.sticky && Math.abs( m.until - ( m.now + 18 * 3600 ) ) < 30, JSON.stringify( m ) );
const crow2 = page.locator( '.misc-pub-sticky-until' );
check( 'classic: row shows until', /^Until /.test( ( await crow2.locator( '.sticky-until-display' ).textContent() ).trim() ) );
await page.locator( '#submitdiv' ).screenshot( { path: path.join( shots, 'classic-running.png' ) } );
// Update without touching it keeps the end.
const kept = m.until;
await page.locator( '#publish' ).click();
await page.waitForURL( /message=1/, { timeout: 30000 } );
m = meta( classicId );
check( 'classic: plain update keeps the end', m.sticky && m.until === kept, JSON.stringify( m ) );
// Change to a time.
await page.locator( '.edit-sticky-until' ).click();
check( 'classic: reopened on keep', ( await page.locator( '#sticky-until-mode' ).inputValue() ) === 'keep' );
await page.locator( '#sticky-until-mode' ).selectOption( 'time' );
await page.locator( '#sticky-until-time' ).fill( '23:00' );
await page.locator( '#sticky-until-fields .save-sticky-until' ).click();
await page.locator( '#publish' ).click();
await page.waitForURL( /message=1/, { timeout: 30000 } );
m = meta( classicId );
const exp23 = Number( php( `echo Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:00' ), time() );` ) );
check( 'classic: time saved', Math.abs( m.until - exp23 ) < 5, JSON.stringify( m ) );
// Cancel restores.
await page.locator( '.edit-sticky-until' ).click();
await page.locator( '#sticky-until-fields .sticky-until-sticky' ).uncheck();
await page.locator( '#sticky-until-fields .cancel-sticky-until' ).click();
check( 'classic: cancel restores WordPress checkbox', await page.locator( '#sticky' ).isChecked() );
// Unstick.
await page.locator( '.edit-sticky-until' ).click();
await page.locator( '#sticky-until-fields .sticky-until-sticky' ).uncheck();
await page.locator( '#sticky-until-fields .save-sticky-until' ).click();
await page.locator( '#publish' ).click();
await page.waitForURL( /message=1/, { timeout: 30000 } );
m = meta( classicId );
check( 'classic: unstick', ! m.sticky && m.until === 0, JSON.stringify( m ) );

// Classic editor, custom type.
const classicNews = wp( 'post', 'create', '--post_type=news', '--post_title=UI test classic news', '--post_status=publish', '--post_author=2', '--porcelain' );
wp( 'post', 'meta', 'update', classicNews, '_dev_classic', '1' );
await page.goto( `${ SITE }/wp-admin/post.php?post=${ classicNews }&action=edit` );
await page.locator( '.edit-sticky-until' ).click();
await page.locator( '#sticky-until-fields .sticky-until-sticky' ).check();
await page.locator( '#sticky-until-mode' ).selectOption( 'hours' );
await page.locator( '#sticky-until-hours' ).fill( '4' );
await page.locator( '#sticky-until-fields .save-sticky-until' ).click();
await page.locator( '#publish' ).click();
await page.waitForURL( /message=1/, { timeout: 30000 } );
m = meta( classicNews );
check( 'classic news: sticky 4 h', m.sticky && Math.abs( m.until - ( m.now + 4 * 3600 ) ) < 30, JSON.stringify( m ) );
const keptNews = m.until;
await page.locator( '#publish' ).click();
await page.waitForURL( /message=1/, { timeout: 30000 } );
m = meta( classicNews );
check( 'classic news: plain update keeps it sticky', m.sticky && m.until === keptNews, JSON.stringify( m ) );
php( `foreach ( array( ${ classicId }, ${ classicNews } ) as $id ) wp_delete_post( $id, true );` );

// ------------------------------------------------------------ Quick Edit.
await page.goto( `${ SITE }/wp-admin/edit.php` );
const row = page.locator( `#post-${ postId }` );
await row.hover();
await row.locator( 'button.editinline' ).click();
const box = page.locator( `#edit-${ postId } .sticky-until-quick-edit` );
await box.waitFor( { state: 'attached' } );
check( 'quick edit: mode none when not sticky', ( await box.locator( '.sticky-until-mode' ).inputValue() ) === 'none' );
check( 'quick edit: fields hidden until sticky is checked', ! ( await box.locator( '.sticky-until-mode' ).isVisible() ) );
await page.locator( `#edit-${ postId } input[name="sticky"]` ).check();
check( 'quick edit: fields show once sticky is checked', await box.locator( '.sticky-until-mode' ).isVisible() );
await page.locator( `#edit-${ postId } input[name="sticky"]` ).uncheck();
check( 'quick edit: fields hide again when unchecked', ! ( await box.locator( '.sticky-until-mode' ).isVisible() ) );
await page.locator( `#edit-${ postId } input[name="sticky"]` ).check();
await box.locator( '.sticky-until-mode' ).selectOption( 'hours' );
check( 'quick edit: hours row shows', await box.locator( '.sticky-until-hours' ).isVisible() );
check( 'quick edit: time row hidden', ! ( await box.locator( '.sticky-until-time' ).isVisible() ) );
await box.locator( '.sticky-until-hours' ).fill( '12' );
await page.locator( `#edit-${ postId }` ).screenshot( { path: path.join( shots, 'quick-edit.png' ) } );
await page.locator( `#edit-${ postId } button.save` ).click();
await page.locator( `#post-${ postId } .post-state:has-text("Sticky until")` ).waitFor( { timeout: 15000 } );
const cell = await page.locator( `#post-${ postId } .column-title .post-state` ).allTextContents();
check( 'title says until when after quick edit', cell.some( t => /^Sticky until (today|\w{3} \w{3} \d+), /.test( t ) ), JSON.stringify( cell ) );
check( 'no visible Sticky column', ! ( await page.locator( 'th#sticky_until' ).isVisible() ) );
const titleWidth = ( await page.locator( 'th#title' ).boundingBox() ).width;
check( 'title column keeps its width', titleWidth > 150, String( titleWidth ) );
m = meta( postId );
check( 'quick edit saved 12 h', m.sticky && Math.abs( m.until - ( m.now + 12 * 3600 ) ) < 30, JSON.stringify( m ) );

// Reopen: prefilled with keep.
await page.locator( `#post-${ postId }` ).hover();
await page.locator( `#post-${ postId } button.editinline` ).click();
const box2 = page.locator( `#edit-${ postId } .sticky-until-quick-edit` );
await box2.waitFor();
check( 'quick edit reopened: fields shown for a sticky post', await box2.locator( '.sticky-until-mode' ).isVisible() );
check( 'quick edit reopened: keep', ( await box2.locator( '.sticky-until-mode' ).inputValue() ) === 'keep' );
const keepText = await box2.locator( '.sticky-until-keep' ).textContent();
check( 'quick edit keep shows the end', /Keep current end: /.test( keepText ), keepText );
await page.locator( `#edit-${ postId } button.cancel` ).click();

// Custom type Quick Edit.
await page.goto( `${ SITE }/wp-admin/edit.php?post_type=news` );
await page.locator( `#post-${ newsId }` ).hover();
await page.locator( `#post-${ newsId } button.editinline` ).click();
const box3 = page.locator( `#edit-${ newsId } .sticky-until-quick-edit` );
await box3.waitFor();
check( 'news quick edit: own sticky box checked', await box3.locator( '.sticky-until-sticky' ).isChecked() );
check( 'news quick edit: fields shown', await box3.locator( '.sticky-until-mode' ).isVisible() );
await box3.locator( '.sticky-until-sticky' ).uncheck();
check( 'news quick edit: fields hide when unchecked', ! ( await box3.locator( '.sticky-until-mode' ).isVisible() ) );
check( 'news quick edit: sticky box itself stays', await box3.locator( '.sticky-until-sticky' ).isVisible() );
await box3.locator( '.sticky-until-sticky' ).check();
await page.locator( `#edit-${ newsId } button.save` ).click();
await page.waitForTimeout( 2500 );
m = meta( newsId );
check( 'news quick edit save keeps it sticky', m.sticky && m.until > m.now, JSON.stringify( m ) );

// ------------------------------------------------------------ Admin bar on the site.
const link = php( `echo get_permalink( ${ postId } );` );
await page.goto( link );
const menu = page.locator( '#wp-admin-bar-sticky-until' );
await menu.waitFor();
check( 'admin bar title', /Sticky until/.test( await menu.locator( '> .ab-item' ).textContent() ) );
await menu.hover();
await page.screenshot( { path: path.join( shots, 'admin-bar.png' ), clip: { x: 0, y: 0, width: 1440, height: 320 } } );
await menu.locator( '#wp-admin-bar-sticky-until-hours-6 a' ).click();
await page.waitForLoadState();
check( 'admin bar returns to the post', page.url().replace( /\/$/, '' ) === link.replace( /\/$/, '' ), page.url() );
m = meta( postId );
check( 'admin bar 6 h', Math.abs( m.until - ( m.now + 6 * 3600 ) ) < 30, JSON.stringify( m ) );
await page.locator( '#wp-admin-bar-sticky-until' ).hover();
await page.locator( '#wp-admin-bar-sticky-until-off a' ).click();
await page.waitForLoadState();
m = meta( postId );
check( 'admin bar unstick', ! m.sticky && m.until === 0, JSON.stringify( m ) );
check( 'admin bar shows not sticky', /Not sticky/.test( await page.locator( '#wp-admin-bar-sticky-until > .ab-item' ).textContent() ) );

// Author sees no menu.
const authorPage = await browser.newPage();
await authorPage.goto( `${ SITE }/wp-login.php` );
await authorPage.fill( '#user_login', 'author' );
await authorPage.fill( '#user_pass', 'author' );
await authorPage.click( '#wp-submit' );
await authorPage.waitForURL( /wp-admin/ );
await authorPage.goto( link );
check( 'author: no admin bar menu', ( await authorPage.locator( '#wp-admin-bar-sticky-until' ).count() ) === 0 );
await authorPage.close();

check( 'no JavaScript errors', errors.length === 0, errors.join( ' | ' ) );
await browser.close();

php( `foreach ( array( ${ postId }, ${ newsId } ) as $id ) wp_delete_post( $id, true );` );
console.log( `\n${ pass } passed, ${ fails.length } failed` );
process.exit( fails.length ? 1 : 0 );

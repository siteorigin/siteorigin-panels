/**
 * rest() recovers a session whose login cookie stops authenticating (#1490).
 *
 * WordPress refuses a REST request with 403 rest_cookie_invalid_nonce when the
 * nonce does not verify for the cookie's user, for example once the cookie's
 * session token is gone. rest() then logs the same user in again in the same
 * request context, warns, and resends the request once. Each test kills a
 * session on demand through the test-only sessions route.
 */
const { expect, test } = require( '@playwright/test' );
const { adminLogin, createUserSession, deleteUser, rest } = require( './helpers' );

const ME = '/wp/v2/users/me';

let admin;
const users = [];
// Users whose sessions a test ended on purpose: warnings about them are expected.
const killed = new Set();
let warnings;
let consoleWarn;

const newAuthor = async () => {
	const session = await createUserSession( admin, 'author' );
	users.push( session );

	return session;
};

// Log the user out everywhere: the session's cookie stops authenticating.
const killSessions = async ( session ) => {
	killed.add( session.username );
	const response = await rest( admin, 'DELETE', `/panels-e2e/v1/sessions/${ session.userId }` );
	expect( response.status, JSON.stringify( response.body ) ).toBe( 200 );
};

// Count calls to the session's re-login, keeping what it does.
const countRelogins = ( session, after, before ) => {
	const counter = { calls: 0 };
	const relogin = session.relogin;
	session.relogin = async () => {
		counter.calls++;
		if ( before ) {
			await before();
		}
		await relogin();
		if ( after ) {
			await after();
		}
	};

	return counter;
};

test.beforeAll( async () => {
	admin = await adminLogin();
} );

test.afterAll( async () => {
	for ( const session of users ) {
		await deleteUser( admin, session.userId );
		await session.context.dispose();
	}
	await admin.context.dispose();
} );

// Collect rest()'s warnings and pass every one on to the log. A warning about a
// session a test ended on purpose is marked [expected], so counts of real
// refusals in a CI log can leave it out.
test.beforeEach( () => {
	warnings = [];
	consoleWarn = console.warn;
	console.warn = ( ...args ) => {
		const text = args.join( ' ' );
		warnings.push( text );
		const expected = [ ...killed ].some( ( username ) => text.includes( username ) );
		consoleWarn( ...( expected ? [ '[expected]', ...args ] : args ) );
	};
} );

test.afterEach( () => {
	console.warn = consoleWarn;
} );

test( 'R1 a refused session logs in again in the same context and the request is sent again', async () => {
	const author = await newAuthor();
	const context = author.context;
	const nonce = author.nonce;
	await killSessions( author );

	const response = await rest( author, 'GET', ME );

	expect( response.status, JSON.stringify( response.body ) ).toBe( 200 );
	expect( response.body.id ).toBe( author.userId );
	expect( author.nonce ).not.toBe( nonce );
	expect( author.context ).toBe( context );
	expect( warnings ).toHaveLength( 1 );
	expect( warnings[ 0 ] ).toContain( author.username );
	expect( warnings[ 0 ] ).toContain( `GET ${ ME }` );
	expect( warnings[ 0 ] ).toContain( 'bad_session_token nonce=fail token=absent' );
} );

test( 'R2 cookies the server set on the context are sent with the request sent again', async () => {
	const author = await newAuthor();
	const set = await rest( author, 'POST', '/panels-e2e/v1/cookie', { data: { name: 'panels_e2e_extra' } } );
	expect( set.status, JSON.stringify( set.body ) ).toBe( 200 );
	await killSessions( author );

	const response = await rest( author, 'GET', '/panels-e2e/v1/cookie', { params: { name: 'panels_e2e_extra' } } );

	expect( response.status, JSON.stringify( response.body ) ).toBe( 200 );
	expect( response.body.present ).toBe( true );
} );

test( 'R3 another 403 is returned as it is, with no login and no warning', async () => {
	const author = await newAuthor();
	const nonce = author.nonce;

	const response = await rest( author, 'GET', '/wp/v2/settings' );

	expect( response.status ).toBe( 403 );
	expect( response.body.code ).toBe( 'rest_forbidden' );
	expect( author.nonce ).toBe( nonce );
	expect( warnings ).toHaveLength( 0 );
} );

test( 'R4 a session with no login details is not retried', async () => {
	const author = await newAuthor();
	await killSessions( author );
	const bare = { context: author.context, nonce: author.nonce };

	const response = await rest( bare, 'GET', ME );

	expect( response.status ).toBe( 403 );
	expect( response.body.code ).toBe( 'rest_cookie_invalid_nonce' );
	expect( warnings ).toHaveLength( 0 );
} );

test( 'R5 the request is sent again only once', async () => {
	const author = await newAuthor();
	// The new login is killed straight away, so the request sent again is refused too.
	const counter = countRelogins( author, () => killSessions( author ) );
	await killSessions( author );

	const response = await rest( author, 'GET', ME );

	expect( response.status ).toBe( 403 );
	expect( response.body.code ).toBe( 'rest_cookie_invalid_nonce' );
	expect( counter.calls ).toBe( 1 );
} );

test( 'R6 calls refused together log in once', async () => {
	const author = await newAuthor();
	await killSessions( author );

	// Count both refusals, and hold the new login until both have reached rest()'s retry.
	const fetch = author.context.fetch.bind( author.context );
	let refusals = 0;
	let bothRefused;
	const refused = new Promise( ( resolve ) => {
		bothRefused = resolve;
	} );
	author.context.fetch = async ( ...args ) => {
		const response = await fetch( ...args );
		if ( response.status() === 403 && ++refusals === 2 ) {
			bothRefused();
		}

		return response;
	};
	const counter = countRelogins( author, null, async () => {
		await refused;
		await new Promise( ( resolve ) => setTimeout( resolve, 250 ) );
	} );

	try {
		const responses = await Promise.all( [ rest( author, 'GET', ME ), rest( author, 'GET', ME ) ] );

		expect( responses.map( ( response ) => response.status ) ).toEqual( [ 200, 200 ] );
		expect( refusals ).toBe( 2 );
		expect( counter.calls ).toBe( 1 );
		expect( warnings ).toHaveLength( 1 );
	} finally {
		bothRefused();
		delete author.context.fetch;
	}
} );

test( 'R7 a refusal that arrives after the new login uses it without logging in again', async () => {
	const author = await newAuthor();
	const counter = countRelogins( author );
	await killSessions( author );

	// Hold the second request's first response until the first call has recovered.
	const fetch = author.context.fetch.bind( author.context );
	let sent = 0;
	let release;
	const held = new Promise( ( resolve ) => {
		release = resolve;
	} );
	author.context.fetch = async ( ...args ) => {
		const index = ++sent;
		const response = await fetch( ...args );
		if ( index === 2 ) {
			await held;
		}

		return response;
	};

	try {
		const first = rest( author, 'GET', ME );
		const second = rest( author, 'GET', ME );
		expect( ( await first ).status ).toBe( 200 );
		release();
		const late = await second;

		expect( late.status, JSON.stringify( late.body ) ).toBe( 200 );
		expect( counter.calls ).toBe( 1 );
		expect( warnings ).toHaveLength( 2 );
		expect( warnings[ 0 ] ).toContain( 'logging in again' );
		expect( warnings[ 1 ] ).toContain( 'bad_session_token' );
		expect( warnings[ 1 ] ).toContain( 'sending it again with the new login' );
	} finally {
		release();
		delete author.context.fetch;
	}
} );

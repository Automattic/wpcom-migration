/**
 * Requests to the plugin's routes, with one nonce refresh when the REST
 * nonce has expired.
 */
import apiFetch from '@wordpress/api-fetch';

export type Outcome< T > =
	| { kind: 'ok'; data: T }
	/** 401 or 403, after any nonce refresh. */
	| { kind: 'forbidden'; code: string }
	/** 404: the route is gone, as when the start is switched off. */
	| { kind: 'gone' }
	/** No answer, a server error, or one that isn't JSON. */
	| { kind: 'error'; status: number };

interface RequestOptions {
	path: string;
	method?: 'GET' | 'POST';
	data?: Record< string, string >;
}

/**
 * Calls a route. parse: false keeps apiFetch from refreshing the nonce on
 * its own, which retries without a limit.
 *
 * @param options   The path, method and any body.
 * @param refreshed Whether the nonce was already refreshed for this request.
 */
export async function request< T >( options: RequestOptions, refreshed = false ): Promise< Outcome< T > > {
	let response: Response;
	try {
		response = await apiFetch< Response, false >( { ...options, parse: false } );
	} catch ( error ) {
		if ( ! isResponse( error ) ) {
			return { kind: 'error', status: 0 };
		}
		response = error;
	}

	if ( response.ok ) {
		try {
			return { kind: 'ok', data: ( await response.json() ) as T };
		} catch {
			return { kind: 'error', status: response.status };
		}
	}

	if ( response.status === 401 || response.status === 403 ) {
		const code = await errorCode( response );
		if ( code === 'rest_cookie_invalid_nonce' && ! refreshed && ( await refreshNonce() ) ) {
			return request< T >( options, true );
		}
		return { kind: 'forbidden', code };
	}

	if ( response.status === 404 ) {
		return { kind: 'gone' };
	}

	return { kind: 'error', status: response.status };
}

/**
 * Asks core's admin-ajax.php?action=rest-nonce for a new REST nonce and
 * hands it to apiFetch.
 *
 * @return Whether a nonce was had.
 */
export async function refreshNonce(): Promise< boolean > {
	const endpoint = apiFetch.nonceEndpoint;
	const middleware = apiFetch.nonceMiddleware;
	if ( ! endpoint || ! middleware ) {
		return false;
	}

	try {
		const response = await window.fetch( endpoint, { credentials: 'same-origin' } );
		const nonce = response.ok ? ( await response.text() ).trim() : '';
		// A nonce is ten hex digits; a logged-out answer is "0".
		if ( ! /^[0-9a-f]{10}$/i.test( nonce ) ) {
			return false;
		}
		middleware.nonce = nonce;
		return true;
	} catch {
		return false;
	}
}

function isResponse( value: unknown ): value is Response {
	return (
		typeof value === 'object' &&
		value !== null &&
		typeof ( value as Response ).status === 'number' &&
		typeof ( value as Response ).json === 'function'
	);
}

async function errorCode( response: Response ): Promise< string > {
	try {
		const body = await response.json();
		return typeof body?.code === 'string' ? body.code : '';
	} catch {
		return '';
	}
}

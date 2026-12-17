/**
 * Pieces the screens share, in the server's markup.
 */
import { __, isRTL } from '@wordpress/i18n';
import type { ReactNode } from 'react';
import type { ScreenData } from './status';

/**
 * One paragraph, with apostrophes curled as the server's wptexturize() does.
 */
export function Sentence( { children }: { children: ReactNode } ) {
	return <p className="wpcom-migration-guidance">{ texturize( children ) }</p>;
}

function texturize( node: ReactNode ): ReactNode {
	if ( typeof node === 'string' ) {
		return node.replace( /(\p{L})'(\p{L})/gu, '$1’$2' );
	}
	if ( Array.isArray( node ) ) {
		return node.map( texturize );
	}
	return node;
}

/**
 * A format's text around one element, in place of its %s or %1$s. Without
 * one, as in a bad translation, the element follows the text.
 *
 * @param format  The translated format.
 * @param element What goes in place of the placeholder.
 */
export function withValue( format: string, element: ReactNode ): ReactNode[] {
	const match = /%(?:1\$)?s/.exec( format );
	if ( ! match ) {
		return [ format, ' ', element ];
	}
	const unescape = ( text: string ) => text.replace( /%%/g, '%' );
	return [
		unescape( format.slice( 0, match.index ) ),
		<span key="value">{ element }</span>,
		unescape( format.slice( match.index + match[ 0 ].length ) ),
	];
}

export function WpcomButton( { url, label, secondary = false }: { url: string; label: string; secondary?: boolean } ) {
	return (
		<a className={ 'wpcom-migration-button' + ( secondary ? ' wpcom-migration-button--secondary' : '' ) } target="_top" href={ url }>
			{ label }
			<svg
				className="wpcom-migration-button__icon"
				width="10"
				height="10"
				viewBox="0 0 10 10"
				fill="none"
				stroke="currentColor"
				strokeWidth="1.5"
				aria-hidden="true"
				focusable="false"
			>
				<path d="M1.5 8.5l7-7M3 1.5h5.5V7" />
			</svg>
		</a>
	);
}

export function KeyButton( { data }: { data: ScreenData } ) {
	if ( ! data.key.button ) {
		return null;
	}

	let label: string = __( 'Add Migration Key', 'wpcom-migration' );
	if ( data.key.button === 'manage' ) {
		label = __( 'Manage Migration Key', 'wpcom-migration' );
	} else if ( data.key.button === 'instead' ) {
		label = __( 'Use Migration Key Instead', 'wpcom-migration' );
	}

	return (
		<a className="wpcom-migration-button wpcom-migration-button--secondary" href={ data.key.url }>
			{ label }
		</a>
	);
}

export function QuietKeyLink( { url }: { url: string } ) {
	return (
		<p className="wpcom-migration-description">
			<a className="wpcom-migration-text-link" href={ url }>
				{ __( 'Add Migration Key', 'wpcom-migration' ) }
			</a>
		</p>
	);
}

export function ExternalLink( { url, label }: { url: string; label: string } ) {
	return (
		<p className="wpcom-migration-description">
			<a className="wpcom-migration-external-link" href={ url } target="_blank" rel="noreferrer">
				<span className="wpcom-migration-external-link__contents">{ label }</span>
				<span className="screen-reader-text"> { __( '(opens in a new tab)', 'wpcom-migration' ) }</span>
				<span className="wpcom-migration-external-link__icon" aria-hidden="true">
					{ isRTL() ? '↖' : '↗' }
				</span>
			</a>
		</p>
	);
}

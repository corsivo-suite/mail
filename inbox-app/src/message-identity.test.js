import * as React from '@wordpress/element';
// React is provided by the declared @wordpress/element dependency.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';

const { createRoot } = React;

describe( 'Inbox message identity', () => {
	let root;
	let apiFetch;

	const click = async ( node ) => {
		await act( async () => {
			node.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );
	};

	beforeEach( async () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
		document.body.innerHTML = '<div id="corsivo-mail-inbox-app"></div>';
		apiFetch = jest.fn( async ( request ) => {
			if ( request.path.endsWith( '/imap-accounts' ) ) {
				return [ { id: 'account-1', label: 'Account' } ];
			}
			if ( request.path.includes( '/inbox?' ) ) {
				return {
					total: 1,
					messages: [
						{
							uid: 42,
							uidvalidity: 1234,
							subject: 'Test message',
							from_email: 'sender@example.test',
						},
					],
				};
			}
			if ( request.path.includes( '/inbox-body?' ) ) {
				return {
					html: '<p>Body</p>',
					attachments: [
						{ index: 0, filename: 'test.txt', size: 4 },
					],
				};
			}
			return {};
		} );
		window.CorsivoMailInbox = { attachmentBase: '/download?nonce=test' };
		window.CorsivoMailInboxUI = {
			ConfirmDialog: ( { isOpen, onConfirm } ) =>
				isOpen ? (
					<button onClick={ onConfirm }>Confirm deletion</button>
				) : null,
		};
		window.wp = {
			element: {
				...React,
				createRoot: ( node ) => {
					root = createRoot( node );
					return root;
				},
			},
			components: {
				Button: ( { children, onClick, disabled } ) => (
					<button onClick={ onClick } disabled={ disabled }>
						{ children }
					</button>
				),
				SelectControl: () => null,
				TextControl: () => null,
				Spinner: () => null,
			},
			apiFetch,
			i18n: { __: ( value ) => value },
		};
		await act( async () => {
			jest.isolateModules( () => require( '../../assets/inbox.js' ) );
		} );
	} );

	afterEach( async () => {
		await act( async () => root.unmount() );
		delete window.wp;
		delete window.CorsivoMailInbox;
		delete window.CorsivoMailInboxUI;
		delete global.IS_REACT_ACT_ENVIRONMENT;
	} );

	it( 'binds body, download and deletion to the listed UIDVALIDITY', async () => {
		await click( document.querySelector( '.corsivo-mail-inbox__message' ) );
		const bodyRequest = apiFetch.mock.calls.find( ( [ request ] ) =>
			request.path.includes( '/inbox-body?' )
		)[ 0 ];
		expect( bodyRequest.path ).toContain( '&uid=42&uidvalidity=1234' );
		expect(
			document.querySelector( '.corsivo-mail-inbox__attachment' ).href
		).toContain( '&uid=42&index=0&uidvalidity=1234' );
		const deleteButton = Array.from(
			document.querySelectorAll( 'button' )
		).find( ( node ) => node.textContent === 'Elimina' );
		await click( deleteButton );
		await click(
			Array.from( document.querySelectorAll( 'button' ) ).find(
				( node ) => node.textContent === 'Confirm deletion'
			)
		);
		const deleteRequest = apiFetch.mock.calls.find( ( [ request ] ) =>
			request.path.endsWith( '/inbox-delete' )
		)[ 0 ];
		expect( deleteRequest.data ).toEqual( {
			account: 'account-1',
			uid: 42,
			uidvalidity: 1234,
		} );
	} );

	it( 'clears the body spinner when a search supersedes a pending message', async () => {
		let finishBody;
		apiFetch.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					finishBody = resolve;
				} )
		);
		await click( document.querySelector( '.corsivo-mail-inbox__message' ) );
		expect(
			document.querySelector( '.corsivo-mail-inbox__loading' )
		).not.toBeNull();
		await click(
			Array.from( document.querySelectorAll( 'button' ) ).find(
				( node ) => node.textContent === 'Cerca'
			)
		);
		expect(
			document.querySelector( '.corsivo-mail-inbox__loading' )
		).toBeNull();
		await act( async () => finishBody( { html: '<p>Stale body</p>' } ) );
		expect(
			document.querySelector( '.corsivo-mail-inbox__body-frame' )
		).toBeNull();
	} );
} );

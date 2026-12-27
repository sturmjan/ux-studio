/**
 * Addresses (category base, archives, attachments, feeds) and the virtual robots.txt with its tester.
 */
import { useEffect, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { api } from '../../app/api';
import { type Field, SettingsFields } from '../../app/SettingsForm';
import { useSection } from './api';
import { Loading, SaveButton } from './Common';
import Htaccess from './Htaccess';
import { type Draft, draftOf, PartFields, PartGate } from './parts';

interface Status {
	url: string;
	physical: boolean;
	subfolder: boolean;
	hidden: boolean;
	default: string;
	bots: { name: string; owner: string }[];
}

interface Preview {
	text: string;
	problems: { line: number; level: 'error' | 'warning'; message: string }[];
}

interface Verdict {
	allowed: boolean;
	agent: string;
	rule: { type: string; path: string; line: number } | null;
}

function addressFields(): Field[] {
	return [
		{ key: 'strip_category_base', type: 'toggle', label: __( 'Remove the category base from addresses', 'ux-studio' ), help: __( 'Old addresses are redirected. A category with the same address as a page or post keeps the base.', 'ux-studio' ), default: false },
		{ key: 'disable_date', type: 'toggle', label: __( 'Switch off date archives', 'ux-studio' ), default: false },
		{ key: 'disable_author', type: 'toggle', label: __( 'Switch off author archives', 'ux-studio' ), default: false },
		{ key: 'author_base', type: 'text', label: __( 'Base of author addresses', 'ux-studio' ), placeholder: 'author', default: '' },
		{
			key: 'attachment_redirect',
			type: 'select',
			label: __( 'Attachment pages', 'ux-studio' ),
			options: { off: __( 'Leave them', 'ux-studio' ), parent: __( 'Redirect to the parent content', 'ux-studio' ) },
			default: 'off',
		},
		{ key: 'attachment_url', type: 'text', label: __( 'Where to send attachments without a parent', 'ux-studio' ), help: __( 'Empty means the home page.', 'ux-studio' ), show_if: { key: 'attachment_redirect', equals: 'parent' }, default: '' },
		{ key: 'remove_replytocom', type: 'toggle', label: __( 'Remove replytocom from comment links', 'ux-studio' ), default: false },
		{ key: 'term_shortcodes', type: 'toggle', label: __( 'Shortcodes in category and tag descriptions', 'ux-studio' ), default: false },
		{ key: 'rss_before', type: 'textarea', label: __( 'Text before feed items', 'ux-studio' ), help: __( 'You can use variables such as %postlink%, %bloglink% and %authorlink%.', 'ux-studio' ), default: '' },
		{ key: 'rss_after', type: 'textarea', label: __( 'Text after feed items', 'ux-studio' ), default: '' },
	];
}

function Editor( { status }: { status: Status } ): JSX.Element {
	const { data, isLoading, error, save, saved } = useSection( 'robots' );
	const [ draft, setDraft ] = useState< Draft >( {} );
	const [ bot, setBot ] = useState( 'Googlebot' );
	const [ url, setUrl ] = useState( '/' );
	const fields: Field[] = [
		{ key: 'content', type: 'textarea', label: __( 'Content of robots.txt', 'ux-studio' ), help: __( 'Leave it empty to keep the default rules of WordPress.', 'ux-studio' ), placeholder: status.default, default: '' },
		{
			key: 'blocked_bots',
			type: 'multiselect',
			label: __( 'Blocked AI crawlers', 'ux-studio' ),
			help: __( 'A crawler may ignore robots.txt; well known ones respect it.', 'ux-studio' ),
			options: Object.fromEntries( status.bots.map( ( b ) => [ b.name, `${ b.name } (${ b.owner })` ] ) ),
			default: [],
		},
		{ key: 'sitemap_line', type: 'toggle', label: __( 'Announce the sitemap', 'ux-studio' ), default: true },
	];
	const preview = useMutation( { mutationFn: ( values: Draft ) => api< Preview >( 'seo/robots/preview', { method: 'POST', body: JSON.stringify( values ) } ) } );
	const test = useMutation( { mutationFn: () => api< Verdict >( 'seo/robots/test', { method: 'POST', body: JSON.stringify( { ...draft, bot, url } ) } ) } );

	useEffect( () => {
		if ( data ) {
			setDraft( draftOf( fields, data ) );
			preview.mutate( draftOf( fields, data ) );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ data ] );

	if ( isLoading ) {
		return <Loading />;
	}
	if ( ! data ) {
		return <p className="uxs-notice__error">{ error instanceof Error ? error.message : '' }</p>;
	}
	const verdict = test.data;

	return (
		<div className="uxs-topic-settings">
			<SettingsFields schema={ fields } draft={ draft } setDraft={ setDraft } />
			<SaveButton pending={ save.isPending } saved={ saved } error={ save.error } onClick={ () => save.mutate( draft ) } />{ ' ' }
			<button type="button" className="button" disabled={ preview.isPending } onClick={ () => preview.mutate( draft ) }>
				{ __( 'Check the result', 'ux-studio' ) }
			</button>
			{ preview.data ? (
				<>
					<pre>{ preview.data.text }</pre>
					<ul role="status">
						{ preview.data.problems.map( ( problem ) => (
							<li key={ `${ problem.line }-${ problem.message }` } className={ 'error' === problem.level ? 'uxs-notice__error' : 'uxs-form__help' }>
								{ /* translators: %d: line number. */ }
								{ sprintf( __( 'Line %d:', 'ux-studio' ), problem.line ) } { problem.message }
							</li>
						) ) }
					</ul>
				</>
			) : null }
			<h2 className="uxs-form__section">{ __( 'Test an address', 'ux-studio' ) }</h2>
			<div className="uxs-form">
				<div className="uxs-form__row">
					<label htmlFor="uxs-robots-bot">{ __( 'Crawler', 'ux-studio' ) }</label>
					<input id="uxs-robots-bot" type="text" list="uxs-robots-bots" value={ bot } onChange={ ( e ) => setBot( e.target.value ) } />
					<datalist id="uxs-robots-bots">
						{ [ 'Googlebot', 'Bingbot', 'SeznamBot', ...status.bots.map( ( b ) => b.name ) ].map( ( name ) => (
							<option key={ name } value={ name } />
						) ) }
					</datalist>
				</div>
				<div className="uxs-form__row">
					<label htmlFor="uxs-robots-url">{ __( 'Address', 'ux-studio' ) }</label>
					<input id="uxs-robots-url" type="text" value={ url } onChange={ ( e ) => setUrl( e.target.value ) } />
				</div>
			</div>
			<button type="button" className="button" disabled={ test.isPending } onClick={ () => test.mutate() }>
				{ __( 'Test', 'ux-studio' ) }
			</button>
			{ test.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ test.error.message }</p> : null }
			{ verdict ? (
				<p role="status">
					<strong>{ verdict.allowed ? __( 'Allowed', 'ux-studio' ) : __( 'Blocked', 'ux-studio' ) }</strong>{ ' ' }
					{ verdict.rule ? <code>{ `${ verdict.rule.type }: ${ verdict.rule.path }` }</code> : __( 'No rule applies.', 'ux-studio' ) }
				</p>
			) : null }
		</div>
	);
}

function Robots(): JSX.Element {
	const { data, isLoading, error } = useQuery( { queryKey: [ 'seo', 'robots', 'status' ], queryFn: () => api< Status >( 'seo/robots/status' ) } );
	if ( isLoading ) {
		return <Loading />;
	}
	if ( ! data ) {
		return <p className="uxs-notice__error">{ error instanceof Error ? error.message : '' }</p>;
	}
	return (
		<>
			{ data.physical ? (
				<div className="uxs-notice">
					<p>{ __( 'There is a robots.txt file in the folder of the site. The web server sends that file, so the settings below have no effect. UX1 Studio never changes the file; remove or rename it to use this editor.', 'ux-studio' ) }</p>
				</div>
			) : null }
			{ data.subfolder ? (
				<div className="uxs-notice">
					<p>{ __( 'The site runs in a subfolder. Crawlers read robots.txt only at the root of the domain, so these rules are not used.', 'ux-studio' ) }</p>
				</div>
			) : null }
			{ data.hidden ? (
				<div className="uxs-notice">
					<p>{ __( 'Search engines are discouraged in Settings > Reading, so WordPress answers with its own rules.', 'ux-studio' ) }</p>
				</div>
			) : null }
			<p>
				<a href={ data.url } target="_blank" rel="noopener noreferrer">{ data.url }</a>
			</p>
			<Editor status={ data } />
		</>
	);
}

export default function Indexing(): JSX.Element {
	return (
		<>
			<h2 className="uxs-form__section">{ __( 'Addresses', 'ux-studio' ) }</h2>
			<PartGate parts={ [ 'urls' ] } label={ __( 'Addresses', 'ux-studio' ) }>
				<PartFields section="urls" fields={ addressFields() } />
			</PartGate>
			<h2 className="uxs-form__section">robots.txt</h2>
			<PartGate parts={ [ 'sitemap', 'urls' ] } label={ __( 'XML sitemap', 'ux-studio' ) }>
				<Robots />
			</PartGate>
			<h2 className="uxs-form__section">.htaccess</h2>
			<PartGate parts={ [ 'sitemap', 'urls' ] } label={ __( 'XML sitemap', 'ux-studio' ) }>
				<Htaccess />
			</PartGate>
		</>
	);
}

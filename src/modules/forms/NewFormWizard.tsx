/**
 * "New form": one place to start empty, from a template, or from an AI description that produces the whole form.
 */
import { useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useMutation } from '@tanstack/react-query';
import { FilePlus2, LayoutTemplate, LoaderCircle, Plus, Sparkles } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import TemplateGallery from './TemplateGallery';
import AiGenerateModal from './AiGenerateModal';
import type { FormDefinition, FormField } from './types';

type Start = 'empty' | 'template' | 'ai';

export default function NewFormWizard( { onCreated }: { onCreated: ( id: number ) => void } ): JSX.Element {
	const [ title, setTitle ] = useState( '' );
	const [ start, setStart ] = useState< Start >( 'template' );

	// An AI reply that arrives after the panel was left must not create a draft.
	const aiOpen = useRef( false );
	useEffect( () => {
		aiOpen.current = start === 'ai';
		return () => {
			aiOpen.current = false;
		};
	}, [ start ] );

	const starts: { id: Start; label: string; help: string; icon: typeof Plus }[] = [
		{ id: 'empty', label: __( 'Blank form', 'ux-studio' ), help: __( 'Start from scratch and add the fields yourself.', 'ux-studio' ), icon: FilePlus2 },
		{ id: 'template', label: __( 'From a template', 'ux-studio' ), help: __( 'Pick a ready-made form and change what you need.', 'ux-studio' ), icon: LayoutTemplate },
		{ id: 'ai', label: __( 'Describe it to AI', 'ux-studio' ), help: __( 'Write what the form is for and AI drafts the whole form.', 'ux-studio' ), icon: Sparkles },
	];

	function created( form: FormDefinition ): void {
		void queryClient.invalidateQueries( { queryKey: [ 'forms', 'list' ] } );
		onCreated( form.id );
	}

	const create = useMutation( {
		mutationFn: ( data: { title: string; fields?: FormField[] } ) =>
			api< FormDefinition >( 'forms', { method: 'POST', body: JSON.stringify( { ...data, status: 'draft' } ) } ),
		onSuccess: created,
	} );

	return (
		<section style={ { marginBottom: 'var(--uxs-sp-5)' } }>
			<div className="uxs-form">
				<div className="uxs-form__row">
					<label htmlFor="uxs-new-form-title">{ __( 'New form title', 'ux-studio' ) }</label>
					<input id="uxs-new-form-title" type="text" value={ title } onChange={ ( e ) => setTitle( e.target.value ) } placeholder={ __( 'e.g. Contact form', 'ux-studio' ) } />
					<p className="uxs-form__help">{ __( 'The name of the form. It is for you in the list, visitors do not see it unless you show it in the form.', 'ux-studio' ) }</p>
				</div>
			</div>

			<div className="uxs-fb-presets" role="group" aria-label={ __( 'How to start', 'ux-studio' ) } style={ { margin: 'var(--uxs-sp-4) 0' } }>
				{ starts.map( ( s ) => (
					<button key={ s.id } type="button" aria-pressed={ start === s.id } className={ `uxs-fb-preset${ start === s.id ? ' is-active' : '' }` } onClick={ () => setStart( s.id ) }>
						<s.icon size={ 18 } aria-hidden="true" />
						<strong>{ s.label }</strong>
						<span>{ s.help }</span>
					</button>
				) ) }
			</div>

			{ start === 'empty' && (
				<>
					<button type="button" className="button button-primary" disabled={ create.isPending } onClick={ () => create.mutate( { title: title.trim() || __( 'New form', 'ux-studio' ) } ) }>
						{ create.isPending ? <LoaderCircle size={ 14 } /> : <Plus size={ 14 } /> } { __( 'Add form', 'ux-studio' ) }
					</button>
					{ create.isError && (
						<p className="uxs-form__help uxs-tpl__error" role="alert">
							{ create.error instanceof Error ? create.error.message : __( 'The form could not be created.', 'ux-studio' ) }
						</p>
					) }
				</>
			) }

			{ start === 'template' && <TemplateGallery title={ title.trim() } onCreated={ onCreated } /> }

			{ start === 'ai' && (
				<AiGenerateModal
					inline
					formId={ 0 }
					onClose={ () => undefined }
					onGenerated={ async ( fields, suggestedTitle ) => {
						if ( ! aiOpen.current ) {
							return;
						}
						await create.mutateAsync( { title: title.trim() || suggestedTitle, fields } );
					} }
				/>
			) }
		</section>
	);
}

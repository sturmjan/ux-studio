/**
 * Google News: publication, content types and the news sitemap.
 */
import { __ } from '@wordpress/i18n';
import { PartGate } from './parts';
import { TermsPicker, TypesPicker } from './Pickers';
import SectionForm from './SectionForm';

export default function News(): JSX.Element {
	return (
		<PartGate parts={ [ 'news' ] } label={ __( 'News', 'ux-studio' ) }>
			<SectionForm
				section="news"
				pickers={ {
					post_types: ( id, label, value, onChange ) => <TypesPicker id={ id } label={ label } value={ value } onChange={ onChange } />,
					excluded_terms: ( id, label, value, onChange ) => <TermsPicker id={ id } label={ label } value={ value } onChange={ onChange } />,
				} }
				intro={ <p className="uxs-form__help">{ __( 'The news sitemap lists what was published in the last 48 hours. Its address is in the sitemap index, so the XML sitemap must be on.', 'ux-studio' ) }</p> }
			/>
		</PartGate>
	);
}

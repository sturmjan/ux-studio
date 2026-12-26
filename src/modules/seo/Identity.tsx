import { __ } from '@wordpress/i18n';
import SectionForm from './SectionForm';

export default function Identity(): JSX.Element {
	return <SectionForm section="entity" intro={ <p className="uxs-form__help">{ __( 'Who is behind the site. Search engines use it in structured data.', 'ux-studio' ) }</p> } />;
}

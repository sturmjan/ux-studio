import { __ } from '@wordpress/i18n';
import SectionForm from './SectionForm';

export default function Social(): JSX.Element {
	return <SectionForm section="social" intro={ <p className="uxs-form__help">{ __( 'How your pages look when somebody shares them on social networks and in chats.', 'ux-studio' ) }</p> } />;
}

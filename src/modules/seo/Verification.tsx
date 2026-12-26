import { __ } from '@wordpress/i18n';
import SectionForm from './SectionForm';

export default function Verification(): JSX.Element {
	return <SectionForm section="verification" intro={ <p className="uxs-form__help">{ __( 'Paste the verification code, or the whole meta tag, you got from the service. The tags are printed on the homepage.', 'ux-studio' ) }</p> } />;
}

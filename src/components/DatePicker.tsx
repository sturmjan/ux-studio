import { useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { CalendarDays, ChevronLeft, ChevronRight, X } from 'lucide-react';

/**
 * Date field with a month calendar in the look of UX1 Studio, instead of the
 * picker of the browser (which differs between Chrome, Firefox and Safari and
 * cannot be styled). The value is always "Y-m-d" or an empty string - the same
 * as <input type="date"> - so it replaces one without changing what is saved.
 */
interface Props {
	value: string;
	onChange: ( value: string ) => void;
	id?: string;
	ariaLabel?: string;
	placeholder?: string;
	/** Earliest day that can be picked ("Y-m-d"). */
	min?: string;
}

const pad = ( n: number ): string => String( n ).padStart( 2, '0' );
const toYmd = ( y: number, m: number, d: number ): string => `${ y }-${ pad( m + 1 ) }-${ pad( d ) }`;

function parse( value: string ): { y: number; m: number; d: number } | null {
	const hit = /^(\d{4})-(\d{2})-(\d{2})$/.exec( value );
	if ( ! hit ) {
		return null;
	}
	return { y: Number( hit[ 1 ] ), m: Number( hit[ 2 ] ) - 1, d: Number( hit[ 3 ] ) };
}

function locale(): string | undefined {
	const wp = window.uxStudioBoot?.locale;
	return wp ? wp.replace( '_', '-' ) : undefined;
}

export default function DatePicker( { value, onChange, id, ariaLabel, placeholder, min }: Props ): JSX.Element {
	const [ open, setOpen ] = useState( false );
	const selected = parse( value );
	const now = new Date();
	const [ view, setView ] = useState( { y: selected?.y ?? now.getFullYear(), m: selected?.m ?? now.getMonth() } );
	const root = useRef< HTMLDivElement >( null );

	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		const away = ( e: MouseEvent ): void => {
			if ( root.current && ! root.current.contains( e.target as Node ) ) {
				setOpen( false );
			}
		};
		const esc = ( e: KeyboardEvent ): void => {
			if ( e.key === 'Escape' ) {
				setOpen( false );
			}
		};
		document.addEventListener( 'mousedown', away );
		document.addEventListener( 'keydown', esc );
		return () => {
			document.removeEventListener( 'mousedown', away );
			document.removeEventListener( 'keydown', esc );
		};
	}, [ open ] );

	const loc = locale();
	const todayYmd = toYmd( now.getFullYear(), now.getMonth(), now.getDate() );
	const shown = selected ? new Intl.DateTimeFormat( loc, { day: 'numeric', month: 'numeric', year: 'numeric' } ).format( new Date( selected.y, selected.m, selected.d ) ) : '';

	// Weeks start on Monday.
	const weekdays = Array.from( { length: 7 }, ( _, i ) => new Intl.DateTimeFormat( loc, { weekday: 'short' } ).format( new Date( 2026, 0, 5 + i ) ) );
	const lead = ( new Date( view.y, view.m, 1 ).getDay() + 6 ) % 7;
	const cells = Array.from( { length: 42 }, ( _, i ) => new Date( view.y, view.m, 1 - lead + i ) );

	const move = ( delta: number ): void => {
		const d = new Date( view.y, view.m + delta, 1 );
		setView( { y: d.getFullYear(), m: d.getMonth() } );
	};

	const pick = ( ymd: string ): void => {
		onChange( ymd );
		setOpen( false );
	};

	return (
		<div className="uxs-datepicker" ref={ root }>
			<div className="uxs-datepicker__field">
				<button
					type="button"
					id={ id }
					className="uxs-input uxs-datepicker__button"
					aria-label={ ariaLabel }
					aria-haspopup="dialog"
					aria-expanded={ open }
					onClick={ () => {
						if ( ! open && selected ) {
							setView( { y: selected.y, m: selected.m } );
						}
						setOpen( ! open );
					} }
				>
					<CalendarDays size={ 14 } aria-hidden="true" />
					<span className={ shown ? '' : 'uxs-datepicker__placeholder' }>{ shown || placeholder || __( 'Choose a date', 'ux-studio' ) }</span>
				</button>
				{ value ? (
					<button type="button" className="uxs-datepicker__clear" aria-label={ __( 'Clear', 'ux-studio' ) } onClick={ () => onChange( '' ) }>
						<X size={ 12 } />
					</button>
				) : null }
			</div>

			{ open ? (
				<div className="uxs-datepicker__pop" role="dialog" aria-label={ __( 'Choose a date', 'ux-studio' ) }>
					<div className="uxs-datepicker__head">
						<button type="button" aria-label={ __( 'Previous month', 'ux-studio' ) } onClick={ () => move( -1 ) }>
							<ChevronLeft size={ 16 } />
						</button>
						<strong>{ new Intl.DateTimeFormat( loc, { month: 'long', year: 'numeric' } ).format( new Date( view.y, view.m, 1 ) ) }</strong>
						<button type="button" aria-label={ __( 'Next month', 'ux-studio' ) } onClick={ () => move( 1 ) }>
							<ChevronRight size={ 16 } />
						</button>
					</div>
					<div className="uxs-datepicker__grid">
						{ weekdays.map( ( w ) => (
							<span key={ w } className="uxs-datepicker__dow">
								{ w }
							</span>
						) ) }
						{ cells.map( ( d ) => {
							const ymd = toYmd( d.getFullYear(), d.getMonth(), d.getDate() );
							const classes = [
								'uxs-datepicker__day',
								d.getMonth() !== view.m ? 'is-out' : '',
								ymd === todayYmd ? 'is-today' : '',
								ymd === value ? 'is-selected' : '',
							]
								.filter( Boolean )
								.join( ' ' );
							return (
								<button key={ ymd } type="button" className={ classes } disabled={ Boolean( min ) && ymd < ( min ?? '' ) } onClick={ () => pick( ymd ) }>
									{ d.getDate() }
								</button>
							);
						} ) }
					</div>
					<div className="uxs-datepicker__foot">
						<button type="button" onClick={ () => pick( '' ) }>
							{ __( 'Clear', 'ux-studio' ) }
						</button>
						<button type="button" onClick={ () => pick( todayYmd ) }>
							{ __( 'Today', 'ux-studio' ) }
						</button>
					</div>
				</div>
			) : null }
		</div>
	);
}

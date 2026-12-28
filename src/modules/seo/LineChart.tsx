/**
 * A small line chart in plain SVG (the plugin ships no chart library).
 */
export interface Point {
	label: string;
	value: number;
}

interface Props {
	points: Point[];
	title: string;
	/** Draw the line upside down: a lower average position is better. */
	invert?: boolean;
}

const W = 600;
const H = 140;
const PAD = 6;

export default function LineChart( { points, title, invert }: Props ): JSX.Element | null {
	if ( ! points.length ) {
		return null;
	}
	const values = points.map( ( p ) => p.value );
	const max = Math.max( ...values, 1 );
	const min = invert ? Math.min( ...values ) : 0;
	const x = ( i: number ): number => ( points.length > 1 ? PAD + ( i * ( W - 2 * PAD ) ) / ( points.length - 1 ) : W / 2 );
	const y = ( v: number ): number => {
		const share = ( v - min ) / Math.max( 0.0001, max - min );
		return PAD + ( invert ? share : 1 - share ) * ( H - 2 * PAD );
	};
	const first = points[ 0 ];
	const last = points[ points.length - 1 ];

	return (
		<figure style={ { margin: '12px 0' } }>
			<figcaption className="uxs-form__help">{ `${ title } (${ invert ? min : 0 } - ${ max })` }</figcaption>
			<svg viewBox={ `0 0 ${ W } ${ H }` } width="100%" role="img" aria-label={ title }>
				<line x1={ PAD } x2={ W - PAD } y1={ H - PAD } y2={ H - PAD } stroke="currentColor" opacity="0.2" />
				<polyline fill="none" stroke="var(--uxs-accent, #2563eb)" strokeWidth="2" points={ points.map( ( p, i ) => `${ x( i ) },${ y( p.value ) }` ).join( ' ' ) } />
				{ points.map( ( p, i ) => (
					<circle key={ p.label } cx={ x( i ) } cy={ y( p.value ) } r="3" fill="var(--uxs-accent, #2563eb)">
						<title>{ `${ p.label }: ${ p.value }` }</title>
					</circle>
				) ) }
			</svg>
			<div className="uxs-actions" style={ { justifyContent: 'space-between' } }>
				<span className="uxs-form__help">{ first?.label }</span>
				<span className="uxs-form__help">{ last?.label }</span>
			</div>
		</figure>
	);
}

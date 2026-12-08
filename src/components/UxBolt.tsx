import type { CSSProperties } from 'react';

/** The UX1 lightning bolt, drawn in a loop like the logo on ux1.cz. `tile` puts it on the black rounded tile. */
export function UxBolt( { size = 28, tile = true }: { size?: number; tile?: boolean } ): JSX.Element {
	return (
		<span className={ `uxs-bolt${ tile ? ' is-tile' : '' }` } style={ { '--s': `${ size }px` } as CSSProperties } aria-hidden="true">
			<svg viewBox="0 0 24 24" focusable="false">
				<path pathLength={ 1 } d="M13 2 3.5 14H11l-1 8 9.5-12H13z" />
			</svg>
		</span>
	);
}

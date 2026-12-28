/**
 * Statistics tab: views, started and submitted forms per day and, for multi-step forms, where people stop
 * (PLAN.md 50.4). The server keeps only daily totals.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useQuery } from '@tanstack/react-query';
import { LoaderCircle } from 'lucide-react';
import { api } from '../../app/api';
import LineChart from '../seo/LineChart';

interface Totals {
	views: number;
	starts: number;
	submissions: number;
}

interface FormStats {
	days: number;
	totals: Totals;
	daily: ( Totals & { day: string } )[];
	steps: { index: number; title: string; reached: number; dropped: number }[];
}

const PERIODS = [ 7, 30, 90, 365 ];

const share = ( part: number, whole: number ): string => ( whole > 0 ? `${ Math.min( 100, Math.round( ( part / whole ) * 100 ) ) } %` : '-' );

export default function StatsTab( { formId }: { formId: number } ): JSX.Element {
	const [ days, setDays ] = useState( 30 );
	const query = useQuery( {
		queryKey: [ 'forms', 'statistics', formId, days ],
		queryFn: () => api< FormStats >( `forms/${ formId }/statistics?days=${ days }` ),
		staleTime: 0,
	} );

	if ( query.isError ) {
		return <p>{ __( 'The statistics could not be loaded.', 'ux-studio' ) }</p>;
	}
	if ( ! query.data ) {
		return (
			<div className="uxs-loading">
				<LoaderCircle size={ 24 } aria-label={ __( 'Loading…', 'ux-studio' ) } />
			</div>
		);
	}

	const { totals, daily, steps } = query.data;
	const tiles: [ string, string | number ][] = [
		[ __( 'Views', 'ux-studio' ), totals.views ],
		[ __( 'Started', 'ux-studio' ), totals.starts ],
		[ __( 'Submissions', 'ux-studio' ), totals.submissions ],
		[ __( 'Completion of started', 'ux-studio' ), share( totals.submissions, totals.starts ) ],
	];
	const most = Math.max( 1, ...steps.map( ( s ) => s.reached ) );
	const empty = totals.views + totals.starts + totals.submissions === 0;

	return (
		<>
			<div className="uxs-actions">
				<label htmlFor="uxs-form-stats-period">{ __( 'Period', 'ux-studio' ) }</label>
				<select id="uxs-form-stats-period" value={ days } onChange={ ( e ) => setDays( Number( e.target.value ) ) }>
					{ PERIODS.map( ( p ) => (
						<option key={ p } value={ p }>
							{ sprintf(
								/* translators: %d: number of days. */
								__( 'Last %d days', 'ux-studio' ),
								p
							) }
						</option>
					) ) }
				</select>
			</div>
			<p className="uxs-form__help">
				{ __( 'Anonymous daily totals only: no cookies and no IP addresses. Bots and logged-in administrators and editors are not counted.', 'ux-studio' ) }
			</p>

			{ empty ? (
				<div className="uxs-fb-empty">{ __( 'No data yet. Publish the form and open it as a logged-out visitor.', 'ux-studio' ) }</div>
			) : (
				<>
					<div className="uxs-card">
						<dl className="uxs-stats">
							{ tiles.map( ( [ label, value ] ) => (
								<div key={ label }>
									<dt className="uxs-form__help uxs-stats__label">{ label }</dt>
									<dd className="uxs-stats__value">{ value }</dd>
								</div>
							) ) }
						</dl>
					</div>

					<LineChart title={ __( 'Views per day', 'ux-studio' ) } points={ daily.map( ( d ) => ( { label: d.day, value: d.views } ) ) } />
					<LineChart title={ __( 'Submissions per day', 'ux-studio' ) } points={ daily.map( ( d ) => ( { label: d.day, value: d.submissions } ) ) } />

					{ steps.length > 0 && (
						<>
							<h2>{ __( 'Where people stop', 'ux-studio' ) }</h2>
							<div className="uxs-table-wrap">
								<table className="uxs-table">
									<thead>
										<tr>
											<th>{ __( 'Step', 'ux-studio' ) }</th>
											<th>{ __( 'Reached', 'ux-studio' ) }</th>
											<th></th>
											<th>{ __( 'Left on this step', 'ux-studio' ) }</th>
										</tr>
									</thead>
									<tbody>
										{ steps.map( ( s ) => (
											<tr key={ s.index }>
												<td>{ `${ s.index + 1 }. ${ s.title }` }</td>
												<td>{ s.reached }</td>
												<td style={ { width: '40%' } }>
													<div style={ { height: 8, background: 'var(--uxs-surface-2)', borderRadius: 999 } } aria-hidden="true">
														<div style={ { width: `${ ( s.reached / most ) * 100 }%`, height: '100%', background: 'var(--uxs-brand)', borderRadius: 999 } } />
													</div>
												</td>
												<td>{ `${ s.dropped } (${ share( s.dropped, s.reached ) })` }</td>
											</tr>
										) ) }
									</tbody>
								</table>
							</div>
							<p className="uxs-form__help">{ __( 'Steps are counted by their order, so after you add, remove or move a step the older numbers may not match.', 'ux-studio' ) }</p>
						</>
					) }
				</>
			) }
		</>
	);
}

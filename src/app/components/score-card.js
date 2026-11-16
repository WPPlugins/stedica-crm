/**
 * A contact's score: grade, fit and engagement, and "Why this score?" with every rule that
 * applies and every receipt.
 */
import { Notice, Spinner } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { request } from '../api';
import { can } from '../data';

const signed = ( n ) => ( n > 0 ? `+${ n }` : String( n ) );

/**
 * A grade such as B2, coloured by its letter.
 *
 * @param {Object} props
 * @param {string} props.grade Grade.
 */
export function GradeBadge( { grade } ) {
	if ( ! grade ) {
		return null;
	}
	return (
		<span className={ `scrm-grade scrm-grade--${ grade[ 0 ].toLowerCase() }` } title={ __( 'Grade: fit letter and engagement level', 'stedica-crm' ) }>
			{ grade }
		</span>
	);
}

/**
 * Receipts grouped by rule, strongest first.
 *
 * @param {Array<Object>} receipts Receipts.
 * @return {Array<Object>} Groups.
 */
function byRule( receipts ) {
	const groups = new Map();
	for ( const receipt of receipts ) {
		const group = groups.get( receipt.rule ) ?? { rule: receipt.rule, now: 0, points: 0, signals: 0, last: receipt.occurred_at, detail: receipt.detail };
		group.now += receipt.now;
		group.points += receipt.points;
		group.signals += receipt.signals;
		groups.set( receipt.rule, group );
	}
	return [ ...groups.values() ].sort( ( a, b ) => Math.abs( b.now ) - Math.abs( a.now ) );
}

export default function ScoreCard( { contactId, reloadKey = 0 } ) {
	const [ score, setScore ] = useState( null );
	useEffect( () => {
		let live = true;
		request( `/contacts/${ contactId }/score` )
			.then( ( result ) => live && setScore( result ) )
			.catch( () => live && setScore( false ) );
		return () => {
			live = false;
		};
	}, [ contactId, reloadKey ] );

	if ( score === false ) {
		return null;
	}
	return (
		<section className="scrm-card scrm-score">
			<h2 className="scrm-card__title">{ __( 'Score', 'stedica-crm' ) }</h2>
			{ score === null && <Spinner /> }
			{ score && score.blocked && (
				<Notice status="info" isDismissible={ false }>
					{ __( 'Not scored: this person objected, or withdrew consent to profiling. Their score history was deleted.', 'stedica-crm' ) }
				</Notice>
			) }
			{ score && ! score.blocked && ! score.models.fit && ! score.models.engagement && (
				<p className="scrm-empty">
					{ __( 'Scoring is not set up yet.', 'stedica-crm' ) } { can( 'settings' ) && <a href="#/scoring/templates">{ __( 'Choose a template', 'stedica-crm' ) }</a> }
				</p>
			) }
			{ score && ! score.blocked && ( score.models.fit || score.models.engagement ) && (
				<>
					<div className="scrm-score__head">
						<GradeBadge grade={ score.grade } />
						<div className="scrm-stats scrm-stats--compact">
							<div className="scrm-stat">
								<span className="scrm-stat__value">{ score.models.fit ? score.fit : '—' }</span>
								<span className="scrm-stat__label">{ __( 'Fit', 'stedica-crm' ) }</span>
							</div>
							<div className="scrm-stat">
								<span className="scrm-stat__value">{ score.models.engagement ? score.engagement : '—' }</span>
								<span className="scrm-stat__label">{ __( 'Engagement', 'stedica-crm' ) }</span>
							</div>
						</div>
					</div>
					{ score.thresholds.length > 0 && (
						<div className="scrm-chips">
							{ score.thresholds.map( ( name ) => (
								<span key={ name } className="scrm-chip">
									{ name }
								</span>
							) ) }
						</div>
					) }
					<details className="scrm-disclosure">
						<summary>{ __( 'Why this score?', 'stedica-crm' ) }</summary>
						{ score.models.fit && (
							<>
								<h3 className="scrm-website__heading">{ __( 'Fit: who they are', 'stedica-crm' ) }</h3>
								{ score.fit_rules.length === 0 ? (
									<p className="scrm-muted">{ __( 'No fit rule matches this contact.', 'stedica-crm' ) }</p>
								) : (
									<ul className="scrm-rows scrm-rows--dense">
										{ score.fit_rules.map( ( rule ) => (
											<li key={ rule.rule } className="scrm-rows__row">
												<span className="scrm-rows__main">{ rule.rule }</span>
												<span className={ `scrm-points${ rule.points < 0 ? ' is-negative' : '' }` }>{ signed( rule.points ) }</span>
											</li>
										) ) }
									</ul>
								) }
							</>
						) }
						{ score.models.engagement && (
							<>
								<h3 className="scrm-website__heading">{ __( 'Engagement: what they did', 'stedica-crm' ) }</h3>
								{ score.receipts.length === 0 ? (
									<p className="scrm-muted">{ __( 'Nothing that earns engagement points yet.', 'stedica-crm' ) }</p>
								) : (
									<ul className="scrm-rows scrm-rows--dense">
										{ byRule( score.receipts ).map( ( group ) => (
											<li key={ group.rule } className="scrm-rows__row">
												<span className="scrm-rows__main">
													<strong>{ group.rule }</strong>
													<span>
														{ [
															/* translators: %d: number of times. */
															sprintf( _n( '%d time', '%d times', group.signals, 'stedica-crm' ), group.signals ),
															/* translators: %s: date. */
															sprintf( __( 'latest %s', 'stedica-crm' ), dateI18n( getSettings().formats.date, group.last ) ),
															group.detail,
														]
															.filter( Boolean )
															.join( ' · ' ) }
													</span>
												</span>
												<span className={ `scrm-points${ group.now < 0 ? ' is-negative' : '' }` } title={ /* translators: %s: points when earned. */ sprintf( __( '%s when earned', 'stedica-crm' ), signed( group.points ) ) }>
													{ signed( Math.round( group.now * 10 ) / 10 ) }
												</span>
											</li>
										) ) }
									</ul>
								) }
								<p className="scrm-muted">
									{ /* translators: %d: number of days. */ sprintf( _n( 'Engagement points halve every %d day, so recent activity counts most.', 'Engagement points halve every %d days, so recent activity counts most.', score.half_life, 'stedica-crm' ), score.half_life ) }
								</p>
							</>
						) }
					</details>
				</>
			) }
		</section>
	);
}

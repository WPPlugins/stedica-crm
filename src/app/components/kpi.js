/**
 * Key figures: a row of tiles with an icon, a label, the value and a note, as on Today.
 */
import { Icon } from '@wordpress/icons';

/**
 * One key figure. With an `href` the whole tile is a link.
 *
 * @param {Object} props      Props.
 * @param {Object} props.tile Tile: { key, label, value, note?, title?, icon, tone, href? }.
 * @return {Element} Tile.
 */
export function KpiTile( { tile } ) {
	const Tag = tile.href ? 'a' : 'div';
	return (
		<Tag
			className={ `scrm-kpi scrm-kpi--${ tile.tone }${ tile.href ? '' : ' scrm-kpi--static' }` }
			href={ tile.href }
		>
			<span className="scrm-kpi__icon" aria-hidden="true">
				<Icon icon={ tile.icon } size={ 22 } />
			</span>
			<span className="scrm-kpi__body">
				<span className="scrm-kpi__label">{ tile.label }</span>
				<span className="scrm-kpi__value" title={ tile.title }>
					{ tile.value }
				</span>
				{ tile.note && (
					<span className="scrm-kpi__note">{ tile.note }</span>
				) }
			</span>
		</Tag>
	);
}

/**
 * A row of key figures.
 *
 * @param {Object}   props       Props.
 * @param {Object[]} props.tiles Tiles.
 * @param {string}   props.label Accessible name of the row.
 * @return {Element} Row.
 */
export default function Kpis( { tiles, label } ) {
	return (
		<section className="scrm-kpis" aria-label={ label }>
			{ tiles.map( ( tile ) => (
				<KpiTile key={ tile.key } tile={ tile } />
			) ) }
		</section>
	);
}

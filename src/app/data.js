/**
 * Boot data printed by App_Data::get(). Capabilities here only shape the UI; the REST API
 * checks every one of them again.
 */
const data = window.stedicaCRMData || {};

export default data;

/**
 * Whether the current user has a CRM capability, by its short name (edit, delete, audit…).
 *
 * @param {string} cap Short capability name.
 * @return {boolean} Whether the user has it.
 */
export const can = ( cap ) => !! data.can?.[ cap ];

export const stages = data.lifecycleStages || [];

/**
 * The translated label of a lifecycle stage.
 *
 * @param {string} value Stage key.
 * @return {string} Label.
 */
export const stageLabel = ( value ) =>
	stages.find( ( stage ) => stage.value === value )?.label ?? value;

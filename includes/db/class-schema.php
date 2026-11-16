<?php
/**
 * Tables owned by the free package.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

defined( 'ABSPATH' ) || exit;

/**
 * Table definitions for dbDelta. TABLES is only ever the free plugin's own list. An
 * extension (the premium package) installs its tables through install_extension(), which
 * records their names in an option, so the free uninstaller can drop them when the site
 * owner asked for everything to be deleted, even though the extension's code is not loaded
 * then. The premium package has no uninstaller of its own (Freemius reserves it).
 *
 * Times are stored in UTC. Personal data never goes into the audit log: entries name
 * the record by type and id only, so erasing a contact leaves nothing behind there.
 *
 * Custom field values are typed (text, number, date), so segment conditions compile to
 * indexed comparisons instead of string matching. The text index is a 150-character prefix
 * so it fits InnoDB's 767-byte key limit on older row formats.
 */
final class Schema {

	/**
	 * Table keys, without the `{prefix}stedica_crm_` part.
	 */
	public const TABLES = array(
		'contacts',
		'companies',
		'audit_log',
		'fields',
		'field_values',
		'tags',
		'contact_tags',
		'lists',
		'contact_lists',
		'segments',
		'activities',
		'tasks',
		'lifecycle_stages',
		'imports',
		'pipelines',
		'pipeline_stages',
		'deals',
		'deal_contacts',
		'deal_items',
		'products',
		'consents',
		'contact_consents',
		'forms',
		'form_entries',
		'visitors',
		'page_events',
		'page_daily',
		'score_models',
		'score_rules',
		'score_events',
		'orders',
		'order_items',
		'carts',
		'campaigns',
		'email_templates',
		'sends',
		'email_events',
		'suppressions',
		'optins',
		'automations',
		'automation_versions',
		'automation_runs',
		'automation_run_steps',
		'automation_members',
		'documents',
		'document_items',
		'document_payments',
		'portal_files',
		'integration_events',
		'mailboxes',
		'messages',
		'push_subscriptions',
		'duplicate_dismissals',
	);

	/**
	 * Option holding the tables extensions installed: owner => list of table keys.
	 */
	public const EXTENSIONS_OPTION = 'stedica_crm_extension_tables';

	/**
	 * Option holding the plugin file of each extension with work to do on uninstall:
	 * owner => plugin basename. Its code may not be loaded by then, so the uninstaller loads it.
	 */
	public const UNINSTALL_OPTION = 'stedica_crm_extension_uninstall';

	/**
	 * Full table name.
	 *
	 * @param string $key A key from TABLES.
	 */
	public static function table( string $key ): string {
		global $wpdb;
		return $wpdb->prefix . 'stedica_crm_' . $key;
	}

	/**
	 * CREATE TABLE statements in dbDelta's format (two spaces after PRIMARY KEY).
	 *
	 * @return list<string>
	 */
	public static function statements(): array {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$wpdb->prefix}stedica_crm_contacts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  email varchar(190) DEFAULT NULL,
  phone varchar(50) NOT NULL DEFAULT '',
  job_title varchar(150) NOT NULL DEFAULT '',
  company_id bigint(20) unsigned DEFAULT NULL,
  owner_id bigint(20) unsigned DEFAULT NULL,
  lifecycle_stage varchar(40) NOT NULL DEFAULT 'lead',
  status varchar(20) NOT NULL DEFAULT 'active',
  wp_user_id bigint(20) unsigned DEFAULT NULL,
  source varchar(100) NOT NULL DEFAULT '',
  first_touch longtext DEFAULT NULL,
  last_touch longtext DEFAULT NULL,
  last_seen_at datetime DEFAULT NULL,
  email_type varchar(12) NOT NULL DEFAULT '',
  fit_score smallint(6) NOT NULL DEFAULT 0,
  engagement_score smallint(6) NOT NULL DEFAULT 0,
  grade char(2) NOT NULL DEFAULT '',
  score_qualified varchar(190) NOT NULL DEFAULT '',
  scored_at datetime DEFAULT NULL,
  orders_count int(10) unsigned NOT NULL DEFAULT 0,
  total_spent decimal(18,2) NOT NULL DEFAULT 0,
  first_order_at datetime DEFAULT NULL,
  last_order_at datetime DEFAULT NULL,
  rfm char(3) NOT NULL DEFAULT '',
  rfm_segment varchar(20) NOT NULL DEFAULT '',
  quality varchar(190) NOT NULL DEFAULT '',
  quality_checked_at datetime DEFAULT NULL,
  name_key varchar(190) NOT NULL DEFAULT '',
  phone_key varchar(20) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  UNIQUE KEY email (email),
  KEY company_id (company_id),
  KEY owner_id (owner_id),
  KEY lifecycle_stage (lifecycle_stage),
  KEY last_name (last_name),
  KEY updated_at (updated_at),
  KEY grade (grade),
  KEY engagement_score (engagement_score),
  KEY fit_score (fit_score),
  KEY total_spent (total_spent),
  KEY last_order_at (last_order_at),
  KEY rfm_segment (rfm_segment),
  KEY created_at (created_at),
  KEY quality_checked_at (quality_checked_at),
  KEY name_key (name_key),
  KEY phone_key (phone_key)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_companies (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  name varchar(190) NOT NULL,
  domain varchar(190) DEFAULT NULL,
  phone varchar(50) NOT NULL DEFAULT '',
  industry varchar(100) NOT NULL DEFAULT '',
  country char(2) NOT NULL DEFAULT '',
  owner_id bigint(20) unsigned DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  logo varchar(255) NOT NULL DEFAULT '',
  logo_checked_at datetime DEFAULT NULL,
  registry varchar(20) NOT NULL DEFAULT '',
  registry_id varchar(40) NOT NULL DEFAULT '',
  legal_name varchar(190) NOT NULL DEFAULT '',
  legal_status varchar(60) NOT NULL DEFAULT '',
  registered_address varchar(255) NOT NULL DEFAULT '',
  registry_checked_at datetime DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY name (name),
  KEY domain (domain),
  KEY owner_id (owner_id),
  KEY updated_at (updated_at),
  KEY logo_checked_at (logo_checked_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_audit_log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  occurred_at datetime NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  action varchar(60) NOT NULL,
  object_type varchar(40) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned DEFAULT NULL,
  meta longtext DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY occurred_at (occurred_at),
  KEY object (object_type,object_id),
  KEY user_id (user_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_fields (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_type varchar(20) NOT NULL,
  field_key varchar(64) NOT NULL,
  label varchar(190) NOT NULL,
  type varchar(20) NOT NULL,
  options longtext DEFAULT NULL,
  position int(10) unsigned NOT NULL DEFAULT 0,
  is_sensitive tinyint(1) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY object_key (object_type,field_key)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_field_values (
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  field_id bigint(20) unsigned NOT NULL,
  value_text varchar(191) DEFAULT NULL,
  value_long longtext DEFAULT NULL,
  value_number decimal(20,6) DEFAULT NULL,
  value_date date DEFAULT NULL,
  PRIMARY KEY  (object_type,object_id,field_id),
  KEY field_text (field_id,value_text(150)),
  KEY field_number (field_id,value_number),
  KEY field_date (field_id,value_date)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_tags (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  color varchar(7) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY name (name)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_contact_tags (
  contact_id bigint(20) unsigned NOT NULL,
  tag_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (contact_id,tag_id),
  KEY tag_id (tag_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_lists (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL,
  description varchar(255) NOT NULL DEFAULT '',
  is_public tinyint(1) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY name (name)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_contact_lists (
  contact_id bigint(20) unsigned NOT NULL,
  list_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'subscribed',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (contact_id,list_id),
  KEY list_status (list_id,status)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_segments (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  object_type varchar(20) NOT NULL DEFAULT 'contact',
  definition longtext NOT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_activities (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  type varchar(30) NOT NULL,
  subject varchar(190) NOT NULL DEFAULT '',
  body longtext DEFAULT NULL,
  meta longtext DEFAULT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  occurred_at datetime NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  KEY object (object_type,object_id,occurred_at),
  KEY type (type),
  KEY type_occurred (type,occurred_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_tasks (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  title varchar(190) NOT NULL,
  notes longtext DEFAULT NULL,
  due_at datetime DEFAULT NULL,
  owner_id bigint(20) unsigned DEFAULT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  company_id bigint(20) unsigned DEFAULT NULL,
  deal_id bigint(20) unsigned DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'open',
  priority varchar(10) NOT NULL DEFAULT 'normal',
  completed_at datetime DEFAULT NULL,
  reminded_at datetime DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY owner_status_due (owner_id,status,due_at),
  KEY status_due (status,due_at),
  KEY contact_id (contact_id),
  KEY company_id (company_id),
  KEY deal_id (deal_id),
  KEY status_completed (status,completed_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_lifecycle_stages (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  stage_key varchar(40) NOT NULL,
  label varchar(100) NOT NULL DEFAULT '',
  position int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY stage_key (stage_key)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_imports (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  file_name varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'uploaded',
  total_rows int(10) unsigned NOT NULL DEFAULT 0,
  processed_rows int(10) unsigned NOT NULL DEFAULT 0,
  created_count int(10) unsigned NOT NULL DEFAULT 0,
  updated_count int(10) unsigned NOT NULL DEFAULT 0,
  skipped_count int(10) unsigned NOT NULL DEFAULT 0,
  error_count int(10) unsigned NOT NULL DEFAULT 0,
  settings longtext DEFAULT NULL,
  errors longtext DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_pipelines (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  pipeline_key varchar(40) NOT NULL DEFAULT '',
  name varchar(100) NOT NULL DEFAULT '',
  position int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_pipeline_stages (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  pipeline_id bigint(20) unsigned NOT NULL,
  stage_key varchar(40) NOT NULL DEFAULT '',
  name varchar(100) NOT NULL DEFAULT '',
  probability tinyint(3) unsigned NOT NULL DEFAULT 0,
  position int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY pipeline_position (pipeline_id,position)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_deals (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  name varchar(190) NOT NULL,
  pipeline_id bigint(20) unsigned NOT NULL,
  stage_id bigint(20) unsigned NOT NULL,
  value decimal(15,2) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  expected_close date DEFAULT NULL,
  outcome varchar(10) NOT NULL DEFAULT 'open',
  lost_reason varchar(190) NOT NULL DEFAULT '',
  closed_at datetime DEFAULT NULL,
  company_id bigint(20) unsigned DEFAULT NULL,
  owner_id bigint(20) unsigned DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  stage_changed_at datetime NOT NULL,
  last_activity_at datetime DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY board (pipeline_id,outcome,stage_id),
  KEY owner_id (owner_id),
  KEY company_id (company_id),
  KEY expected_close (expected_close),
  KEY closed (outcome,closed_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_deal_contacts (
  deal_id bigint(20) unsigned NOT NULL,
  contact_id bigint(20) unsigned NOT NULL,
  role varchar(50) NOT NULL DEFAULT '',
  is_primary tinyint(1) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (deal_id,contact_id),
  KEY contact_id (contact_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_deal_items (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  deal_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned DEFAULT NULL,
  source varchar(20) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL,
  sku varchar(100) NOT NULL DEFAULT '',
  quantity decimal(12,2) NOT NULL DEFAULT 1,
  unit_price decimal(15,2) NOT NULL DEFAULT 0,
  discount decimal(5,2) NOT NULL DEFAULT 0,
  total decimal(15,2) NOT NULL DEFAULT 0,
  position int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY deal_position (deal_id,position)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_products (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  name varchar(190) NOT NULL,
  sku varchar(100) NOT NULL DEFAULT '',
  price decimal(15,2) NOT NULL DEFAULT 0,
  description text DEFAULT NULL,
  owner_id bigint(20) unsigned DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY name (name)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_consents (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  contact_id bigint(20) unsigned NOT NULL,
  purpose varchar(30) NOT NULL,
  status varchar(20) NOT NULL,
  source varchar(40) NOT NULL DEFAULT '',
  form_id bigint(20) unsigned DEFAULT NULL,
  wording text DEFAULT NULL,
  wording_hash char(64) NOT NULL DEFAULT '',
  note varchar(255) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  user_agent varchar(255) NOT NULL DEFAULT '',
  recorded_by bigint(20) unsigned DEFAULT NULL,
  occurred_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY contact_purpose (contact_id,purpose,occurred_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_contact_consents (
  contact_id bigint(20) unsigned NOT NULL,
  purpose varchar(30) NOT NULL,
  status varchar(20) NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (contact_id,purpose),
  KEY purpose_status (purpose,status)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_forms (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  name varchar(190) NOT NULL,
  provider varchar(30) NOT NULL DEFAULT 'builtin',
  provider_form varchar(100) NOT NULL DEFAULT '',
  enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
  fields longtext DEFAULT NULL,
  settings longtext DEFAULT NULL,
  submissions int(10) unsigned NOT NULL DEFAULT 0,
  last_submission_at datetime DEFAULT NULL,
  owner_id bigint(20) unsigned DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY provider_form (provider,provider_form)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_form_entries (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  form_id bigint(20) unsigned NOT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  outcome varchar(20) NOT NULL DEFAULT 'accepted',
  data longtext DEFAULT NULL,
  page_url varchar(255) NOT NULL DEFAULT '',
  message varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY form_created (form_id,created_at),
  KEY contact_id (contact_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_visitors (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  visitor_key char(32) NOT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  country char(2) NOT NULL DEFAULT '',
  first_touch longtext DEFAULT NULL,
  last_touch longtext DEFAULT NULL,
  page_views int(10) unsigned NOT NULL DEFAULT 0,
  first_seen_at datetime NOT NULL,
  last_seen_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY visitor_key (visitor_key),
  KEY contact_id (contact_id),
  KEY last_seen_at (last_seen_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_page_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  visitor_id bigint(20) unsigned NOT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  type varchar(20) NOT NULL DEFAULT 'view',
  path varchar(255) NOT NULL DEFAULT '',
  post_id bigint(20) unsigned DEFAULT NULL,
  page_group varchar(40) NOT NULL DEFAULT '',
  query varchar(190) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY visitor_created (visitor_id,created_at),
  KEY contact_created (contact_id,created_at),
  KEY group_created (page_group,created_at),
  KEY created_at (created_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_page_daily (
  day date NOT NULL,
  page_group varchar(40) NOT NULL DEFAULT '',
  views int(10) unsigned NOT NULL DEFAULT 0,
  visitors int(10) unsigned NOT NULL DEFAULT 0,
  searches int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,page_group)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_score_models (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(20) NOT NULL,
  name varchar(100) NOT NULL DEFAULT '',
  settings longtext DEFAULT NULL,
  is_default tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY kind (kind,is_default)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_score_rules (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  model_id bigint(20) unsigned NOT NULL,
  name varchar(190) NOT NULL DEFAULT '',
  signal_key varchar(60) NOT NULL DEFAULT '',
  params longtext DEFAULT NULL,
  points smallint(6) NOT NULL DEFAULT 0,
  cap_points smallint(6) DEFAULT NULL,
  cap_period varchar(10) NOT NULL DEFAULT '',
  enabled tinyint(1) NOT NULL DEFAULT 1,
  position int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY model_position (model_id,position)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_score_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  contact_id bigint(20) unsigned NOT NULL,
  model_id bigint(20) unsigned NOT NULL,
  rule_id bigint(20) unsigned DEFAULT NULL,
  rule_name varchar(190) NOT NULL DEFAULT '',
  signal_key varchar(60) NOT NULL DEFAULT '',
  day date NOT NULL,
  signals int(10) unsigned NOT NULL DEFAULT 1,
  points smallint(6) NOT NULL DEFAULT 0,
  detail varchar(190) NOT NULL DEFAULT '',
  occurred_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY contact_model (contact_id,model_id,occurred_at),
  KEY rule_id (rule_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_orders (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(20) NOT NULL DEFAULT 'woocommerce',
  order_id bigint(20) unsigned NOT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  number varchar(40) NOT NULL DEFAULT '',
  status varchar(30) NOT NULL DEFAULT '',
  paid tinyint(1) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  total decimal(18,2) NOT NULL DEFAULT 0,
  refunded decimal(18,2) NOT NULL DEFAULT 0,
  items_count int(10) unsigned NOT NULL DEFAULT 0,
  deal_id bigint(20) unsigned DEFAULT NULL,
  ordered_at datetime NOT NULL,
  paid_at datetime DEFAULT NULL,
  synced_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY source_order (source,order_id),
  KEY contact_paid (contact_id,paid,ordered_at),
  KEY paid_ordered (paid,ordered_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_order_items (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(20) NOT NULL DEFAULT 'woocommerce',
  order_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
  name varchar(190) NOT NULL DEFAULT '',
  quantity decimal(12,2) NOT NULL DEFAULT 0,
  total decimal(18,2) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY order_id (order_id),
  KEY source_order (source,order_id),
  KEY product_id (product_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_carts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  cart_key varchar(80) NOT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  email varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'active',
  items longtext DEFAULT NULL,
  items_count int(10) unsigned NOT NULL DEFAULT 0,
  total decimal(18,2) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  consent varchar(10) NOT NULL DEFAULT '',
  consent_wording text DEFAULT NULL,
  order_id bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  abandoned_at datetime DEFAULT NULL,
  closed_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY cart_key (cart_key),
  KEY status_updated (status,updated_at),
  KEY email (email),
  KEY contact_id (contact_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_campaigns (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  name varchar(190) NOT NULL,
  type varchar(20) NOT NULL DEFAULT 'campaign',
  status varchar(20) NOT NULL DEFAULT 'draft',
  subject varchar(255) NOT NULL DEFAULT '',
  subject_b varchar(255) NOT NULL DEFAULT '',
  preheader varchar(255) NOT NULL DEFAULT '',
  from_name varchar(190) NOT NULL DEFAULT '',
  from_email varchar(190) NOT NULL DEFAULT '',
  reply_to varchar(190) NOT NULL DEFAULT '',
  content longtext DEFAULT NULL,
  design longtext DEFAULT NULL,
  audience longtext DEFAULT NULL,
  settings longtext DEFAULT NULL,
  scheduled_at datetime DEFAULT NULL,
  started_at datetime DEFAULT NULL,
  finished_at datetime DEFAULT NULL,
  prepared_to bigint(20) unsigned NOT NULL DEFAULT 0,
  owner_id bigint(20) unsigned DEFAULT NULL,
  recipients int(10) unsigned NOT NULL DEFAULT 0,
  sent int(10) unsigned NOT NULL DEFAULT 0,
  failed int(10) unsigned NOT NULL DEFAULT 0,
  skipped int(10) unsigned NOT NULL DEFAULT 0,
  opens int(10) unsigned NOT NULL DEFAULT 0,
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  unsubscribes int(10) unsigned NOT NULL DEFAULT 0,
  bounces int(10) unsigned NOT NULL DEFAULT 0,
  complaints int(10) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY type_status (type,status),
  KEY status_scheduled (status,scheduled_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_email_templates (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  name varchar(190) NOT NULL,
  subject varchar(255) NOT NULL DEFAULT '',
  preheader varchar(255) NOT NULL DEFAULT '',
  content longtext DEFAULT NULL,
  design longtext DEFAULT NULL,
  owner_id bigint(20) unsigned DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_sends (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  idem varchar(100) NOT NULL,
  kind varchar(20) NOT NULL DEFAULT 'campaign',
  campaign_id bigint(20) unsigned DEFAULT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  cart_id bigint(20) unsigned DEFAULT NULL,
  run_id bigint(20) unsigned DEFAULT NULL,
  email varchar(190) NOT NULL DEFAULT '',
  variant char(1) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'queued',
  reason varchar(40) NOT NULL DEFAULT '',
  detail varchar(255) NOT NULL DEFAULT '',
  connection varchar(20) NOT NULL DEFAULT '',
  provider varchar(20) NOT NULL DEFAULT '',
  message_id varchar(190) NOT NULL DEFAULT '',
  claim char(32) DEFAULT NULL,
  send_after datetime DEFAULT NULL,
  queued_at datetime NOT NULL,
  claimed_at datetime DEFAULT NULL,
  sent_at datetime DEFAULT NULL,
  opened_at datetime DEFAULT NULL,
  opens smallint(5) unsigned NOT NULL DEFAULT 0,
  clicked_at datetime DEFAULT NULL,
  clicks smallint(5) unsigned NOT NULL DEFAULT 0,
  bounced_at datetime DEFAULT NULL,
  bounce_type varchar(10) NOT NULL DEFAULT '',
  complained_at datetime DEFAULT NULL,
  unsubscribed_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idem (idem),
  KEY status_after (status,send_after),
  KEY campaign_status (campaign_id,status),
  KEY claim (claim),
  KEY contact_id (contact_id),
  KEY email (email),
  KEY message_id (message_id),
  KEY cart_id (cart_id),
  KEY run_id (run_id),
  KEY sent_at (sent_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_email_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  send_id bigint(20) unsigned NOT NULL,
  campaign_id bigint(20) unsigned DEFAULT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  type varchar(20) NOT NULL,
  link smallint(5) unsigned DEFAULT NULL,
  url text DEFAULT NULL,
  detail varchar(255) NOT NULL DEFAULT '',
  occurred_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY send_id (send_id),
  KEY campaign_type (campaign_id,type),
  KEY contact_occurred (contact_id,occurred_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_suppressions (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  email varchar(190) NOT NULL,
  reason varchar(20) NOT NULL,
  detail varchar(255) NOT NULL DEFAULT '',
  source varchar(40) NOT NULL DEFAULT '',
  soft_bounces tinyint(3) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email (email),
  KEY reason (reason)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_optins (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  contact_id bigint(20) unsigned NOT NULL,
  list_id bigint(20) unsigned NOT NULL,
  form_id bigint(20) unsigned DEFAULT NULL,
  wording text DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  ip varchar(45) NOT NULL DEFAULT '',
  user_agent varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  confirmed_at datetime DEFAULT NULL,
  confirm_ip varchar(45) NOT NULL DEFAULT '',
  confirm_user_agent varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY contact_list (contact_id,list_id),
  KEY status_created (status,created_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_automations (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  name varchar(190) NOT NULL,
  description varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'draft',
  trigger_key varchar(60) NOT NULL DEFAULT '',
  definition longtext DEFAULT NULL,
  live_version_id bigint(20) unsigned DEFAULT NULL,
  hook_key char(32) DEFAULT NULL,
  owner_id bigint(20) unsigned DEFAULT NULL,
  entered int(10) unsigned NOT NULL DEFAULT 0,
  completed int(10) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  UNIQUE KEY hook_key (hook_key),
  KEY status_trigger (status,trigger_key)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_automation_versions (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  automation_id bigint(20) unsigned NOT NULL,
  number int(10) unsigned NOT NULL,
  definition longtext NOT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY automation_number (automation_id,number)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_automation_runs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  automation_id bigint(20) unsigned NOT NULL,
  version_id bigint(20) unsigned NOT NULL,
  contact_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  step varchar(20) NOT NULL DEFAULT '',
  due_at datetime DEFAULT NULL,
  idem varchar(190) NOT NULL,
  live_key varchar(60) DEFAULT NULL,
  depth tinyint(3) unsigned NOT NULL DEFAULT 0,
  context longtext DEFAULT NULL,
  reason varchar(40) NOT NULL DEFAULT '',
  claim char(32) DEFAULT NULL,
  claimed_at datetime DEFAULT NULL,
  started_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  finished_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idem (idem),
  UNIQUE KEY live_key (live_key),
  KEY status_due (status,due_at),
  KEY automation_status (automation_id,status),
  KEY contact_status (contact_id,status),
  KEY claim (claim),
  KEY started_at (started_at),
  KEY finished_at (finished_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_automation_run_steps (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL,
  automation_id bigint(20) unsigned NOT NULL,
  step_id varchar(20) NOT NULL,
  type varchar(30) NOT NULL,
  status varchar(20) NOT NULL,
  branch varchar(10) NOT NULL DEFAULT '',
  reason varchar(40) NOT NULL DEFAULT '',
  detail varchar(255) NOT NULL DEFAULT '',
  started_at datetime NOT NULL,
  finished_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY run_step (run_id,step_id),
  KEY automation_step (automation_id,step_id,status)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_automation_members (
  automation_id bigint(20) unsigned NOT NULL,
  contact_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (automation_id,contact_id),
  KEY contact_id (contact_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_documents (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  type varchar(10) NOT NULL DEFAULT 'quote',
  seq int(10) unsigned DEFAULT NULL,
  number varchar(60) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'draft',
  title varchar(190) NOT NULL DEFAULT '',
  contact_id bigint(20) unsigned DEFAULT NULL,
  company_id bigint(20) unsigned DEFAULT NULL,
  deal_id bigint(20) unsigned DEFAULT NULL,
  quote_id bigint(20) unsigned DEFAULT NULL,
  owner_id bigint(20) unsigned DEFAULT NULL,
  currency char(3) NOT NULL DEFAULT '',
  issue_date date DEFAULT NULL,
  due_date date DEFAULT NULL,
  prices_include_tax tinyint(1) unsigned NOT NULL DEFAULT 0,
  notes text DEFAULT NULL,
  terms text DEFAULT NULL,
  subtotal decimal(15,3) NOT NULL DEFAULT 0,
  discount_total decimal(15,3) NOT NULL DEFAULT 0,
  tax_total decimal(15,3) NOT NULL DEFAULT 0,
  total decimal(15,3) NOT NULL DEFAULT 0,
  amount_paid decimal(15,3) NOT NULL DEFAULT 0,
  taxes text DEFAULT NULL,
  bill_to text DEFAULT NULL,
  seller text DEFAULT NULL,
  content_hash char(64) NOT NULL DEFAULT '',
  sent_at datetime DEFAULT NULL,
  viewed_at datetime DEFAULT NULL,
  accepted_at datetime DEFAULT NULL,
  accepted_name varchar(190) NOT NULL DEFAULT '',
  declined_at datetime DEFAULT NULL,
  decline_reason varchar(500) NOT NULL DEFAULT '',
  issued_at datetime DEFAULT NULL,
  paid_at datetime DEFAULT NULL,
  voided_at datetime DEFAULT NULL,
  overdue_at datetime DEFAULT NULL,
  wc_order_id bigint(20) unsigned DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  version int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  UNIQUE KEY type_seq (type,seq),
  KEY type_status (type,status,due_date),
  KEY contact_id (contact_id),
  KEY company_id (company_id),
  KEY deal_id (deal_id),
  KEY quote_id (quote_id),
  KEY owner_id (owner_id),
  KEY updated_at (updated_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_document_items (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  document_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned DEFAULT NULL,
  source varchar(20) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL,
  description text DEFAULT NULL,
  sku varchar(100) NOT NULL DEFAULT '',
  quantity decimal(12,2) NOT NULL DEFAULT 1,
  unit_price decimal(15,3) NOT NULL DEFAULT 0,
  discount decimal(5,2) NOT NULL DEFAULT 0,
  tax_key varchar(20) NOT NULL DEFAULT '',
  tax_name varchar(60) NOT NULL DEFAULT '',
  tax_rate decimal(6,3) NOT NULL DEFAULT 0,
  total decimal(15,3) NOT NULL DEFAULT 0,
  position int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY document_position (document_id,position)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_document_payments (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  document_id bigint(20) unsigned NOT NULL,
  amount decimal(15,3) NOT NULL DEFAULT 0,
  method varchar(20) NOT NULL DEFAULT 'other',
  reference varchar(190) NOT NULL DEFAULT '',
  paid_on date NOT NULL,
  wc_order_id bigint(20) unsigned DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY document_id (document_id),
  KEY wc_order_id (wc_order_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_portal_files (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  contact_id bigint(20) unsigned NOT NULL,
  name varchar(190) NOT NULL,
  file varchar(190) NOT NULL,
  mime varchar(100) NOT NULL DEFAULT '',
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  note varchar(500) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  downloaded_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY contact_id (contact_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_integration_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  integration varchar(40) NOT NULL,
  event varchar(40) NOT NULL,
  ref varchar(150) NOT NULL,
  contact_id bigint(20) unsigned DEFAULT NULL,
  activity_id bigint(20) unsigned DEFAULT NULL,
  occurred_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY ref_occurred (ref,occurred_at),
  KEY contact_id (contact_id),
  KEY occurred_at (occurred_at)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_mailboxes (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  label varchar(100) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  host varchar(190) NOT NULL,
  port smallint(5) unsigned NOT NULL DEFAULT 993,
  security varchar(10) NOT NULL DEFAULT 'ssl',
  username varchar(190) NOT NULL DEFAULT '',
  secret text DEFAULT NULL,
  folders varchar(255) NOT NULL DEFAULT 'INBOX',
  state longtext DEFAULT NULL,
  active tinyint(1) unsigned NOT NULL DEFAULT 1,
  checked_at datetime DEFAULT NULL,
  last_error varchar(255) NOT NULL DEFAULT '',
  logged int(10) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_messages (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  hash char(64) NOT NULL,
  contact_id bigint(20) unsigned NOT NULL,
  activity_id bigint(20) unsigned NOT NULL,
  mailbox_id bigint(20) unsigned NOT NULL DEFAULT 0,
  direction varchar(3) NOT NULL DEFAULT 'in',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY hash_contact (hash,contact_id),
  KEY contact_id (contact_id),
  KEY activity_id (activity_id),
  KEY mailbox_id (mailbox_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_push_subscriptions (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  endpoint_hash char(64) NOT NULL,
  endpoint text NOT NULL,
  p256dh varchar(120) NOT NULL,
  auth varchar(40) NOT NULL,
  device varchar(100) NOT NULL DEFAULT '',
  failures smallint(5) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  last_used_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY endpoint_hash (endpoint_hash),
  KEY user_id (user_id)
) {$collate};",
			"CREATE TABLE {$wpdb->prefix}stedica_crm_duplicate_dismissals (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  low_id bigint(20) unsigned NOT NULL,
  high_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY pair (low_id,high_id),
  KEY high_id (high_id)
) {$collate};",
		);
	}

	/**
	 * Creates or updates every table to the shape above. Safe to run repeatedly.
	 */
	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( self::statements() );
	}

	/**
	 * Creates or updates an extension's tables and records them for the uninstaller. Safe
	 * to run repeatedly. A table is refused, with a notice for developers, when its key is
	 * malformed, is a free table, belongs to another extension, or when its statement does
	 * not create exactly that table.
	 *
	 * @param string                $owner      The extension, e.g. `premium`.
	 * @param array<string, string> $statements Table key => CREATE TABLE statement for
	 *                                          self::table( $key ), in dbDelta's format.
	 * @return list<string> The keys installed.
	 */
	public static function install_extension( string $owner, array $statements ): array {
		$owner = sanitize_key( $owner );
		if ( '' === $owner ) {
			_doing_it_wrong( __METHOD__, 'An extension needs an owner name.', '1.6.0' );
			return array();
		}
		$recorded = self::extension_tables();
		$taken    = array();
		foreach ( $recorded as $other => $keys ) {
			if ( $other !== $owner ) {
				$taken = array_merge( $taken, $keys );
			}
		}
		$valid = array();
		foreach ( $statements as $key => $sql ) {
			$key = (string) $key;
			$why = '';
			if ( ! preg_match( '/^[a-z][a-z0-9_]{1,40}$/', $key ) ) {
				$why = 'a malformed table key';
			} elseif ( in_array( $key, self::TABLES, true ) ) {
				$why = 'a free table';
			} elseif ( in_array( $key, $taken, true ) ) {
				$why = 'a table another extension owns';
			} elseif ( ! str_starts_with( ltrim( (string) $sql ), 'CREATE TABLE ' . self::table( $key ) . ' (' ) ) {
				$why = 'a statement that does not create that table';
			}
			if ( '' !== $why ) {
				_doing_it_wrong( __METHOD__, esc_html( "Table {$key} refused: {$why}." ), '1.6.0' );
				continue;
			}
			$valid[ $key ] = (string) $sql;
		}
		if ( ! $valid ) {
			return array();
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( array_values( $valid ) );

		// Recorded keys are only ever added: a table an older version created is still
		// on the site, and the uninstaller must still find it.
		$keys = array_values( array_unique( array_merge( $recorded[ $owner ] ?? array(), array_keys( $valid ) ) ) );
		sort( $keys );
		$recorded[ $owner ] = $keys;
		update_option( self::EXTENSIONS_OPTION, $recorded, false );
		return array_keys( $valid );
	}

	/**
	 * Tables extensions installed, by owner.
	 *
	 * @return array<string, list<string>>
	 */
	public static function extension_tables(): array {
		$stored = get_option( self::EXTENSIONS_OPTION, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $owner => $keys ) {
			$keys = array_values(
				array_filter(
					array_map( 'strval', (array) $keys ),
					static function ( string $key ): bool {
						return (bool) preg_match( '/^[a-z][a-z0-9_]{1,40}$/', $key ) && ! in_array( $key, self::TABLES, true );
					}
				)
			);
			if ( $keys ) {
				$out[ (string) $owner ] = $keys;
			}
		}
		return $out;
	}

	/**
	 * Records an extension's plugin file, so the uninstaller can give it a last word. It hooks
	 * `stedica_crm_before_uninstall` in that file, and the hook fires once per site.
	 *
	 * @param string $owner    The extension, e.g. `premium`.
	 * @param string $basename Its plugin basename, `folder/file.php`.
	 */
	public static function record_uninstall( string $owner, string $basename ): void {
		$owner = sanitize_key( $owner );
		if ( '' === $owner || ! self::is_plugin_basename( $basename ) ) {
			_doing_it_wrong( __METHOD__, 'An extension needs an owner name and a plugin basename.', '1.6.0' );
			return;
		}
		$recorded           = get_option( self::UNINSTALL_OPTION, array() );
		$recorded           = is_array( $recorded ) ? $recorded : array();
		$recorded[ $owner ] = $basename;
		update_option( self::UNINSTALL_OPTION, $recorded, false );
	}

	/**
	 * Gives every recorded extension its last word. An extension that fails, or that is gone,
	 * never stops the plugin's own uninstall.
	 */
	public static function uninstall_extensions(): void {
		$recorded = get_option( self::UNINSTALL_OPTION, array() );
		foreach ( is_array( $recorded ) ? $recorded : array() as $basename ) {
			$path = WP_PLUGIN_DIR . '/' . (string) $basename;
			if ( self::is_plugin_basename( (string) $basename ) && is_readable( $path ) ) {
				try {
					include_once $path;
				} catch ( \Throwable $failed ) {
					unset( $failed );
				}
			}
		}
		try {
			/**
			 * Fires for each site as the plugin is uninstalled, before anything is deleted.
			 */
			do_action( 'stedica_crm_before_uninstall' );
		} catch ( \Throwable $failed ) {
			unset( $failed );
		}
	}

	/**
	 * Whether a stored value is a plain `folder/file.php`, so nothing else can be loaded.
	 *
	 * @param string $basename Value.
	 */
	private static function is_plugin_basename( string $basename ): bool {
		return 1 === preg_match( '#^[a-z0-9][a-z0-9_-]*/[a-z0-9][a-z0-9_-]*\.php$#', $basename );
	}

	/**
	 * Drops every table an extension recorded, and the record. Part of drop().
	 */
	public static function drop_extensions(): void {
		global $wpdb;
		foreach ( self::extension_tables() as $keys ) {
			foreach ( $keys as $key ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall, on tables an extension recorded under the plugin's prefix.
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $key ) ) );
			}
		}
		delete_option( self::EXTENSIONS_OPTION );
		delete_option( self::UNINSTALL_OPTION );
	}

	/**
	 * Drops every free table and every table an extension recorded. Only the uninstaller
	 * calls this, and only when the site owner asked for data to be deleted.
	 */
	public static function drop(): void {
		global $wpdb;
		self::drop_extensions();
		foreach ( self::TABLES as $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall, on the plugin's own tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $key ) ) );
		}
	}
}

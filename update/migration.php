<?php
declare(strict_types=1);
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {http_response_code(404);exit;}

// Validate the existing trial tables before expanding the shared draft domain. The definitions are also checked against the
// consolidated schema by the disposable upgrade test.
$ddl=[
'trial_offer_guard'=><<<'SQL'
CREATE TABLE `trial_offer_guard` (
  `id` tinyint(3) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `ck_trial_offer_guard` CHECK (`id` = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
'trial_offers'=><<<'SQL'
CREATE TABLE `trial_offers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `group_id` int(11) NOT NULL,
  `plan_id` int(11) NOT NULL,
  `server_id` int(11) NOT NULL,
  `volume_bytes` bigint(20) unsigned NOT NULL,
  `duration_seconds` bigint(20) unsigned NOT NULL,
  `eligibility` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `priority` int(11) NOT NULL DEFAULT 0,
  `status` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'paused',
  `starts_at` bigint(20) DEFAULT NULL,
  `ends_at` bigint(20) DEFAULT NULL,
  `current_round` int(10) unsigned NOT NULL DEFAULT 1,
  `revision` char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_trial_offer_priority` (`status`,`priority`,`id`),
  CONSTRAINT `ck_trial_offer_terms` CHECK (char_length(trim(`name`)) > 0 and `group_id` > 0 and `plan_id` > 0 and `server_id` > 0 and `volume_bytes` > 0 and `duration_seconds` > 0 and `current_round` > 0 and `eligibility` in ('first','regrant','both') and `status` in ('open','paused') and (`starts_at` is null or `starts_at` > 0) and (`ends_at` is null or `ends_at` > 0) and (`starts_at` is null or `ends_at` is null or `ends_at` > `starts_at`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
'trial_offer_rounds'=><<<'SQL'
CREATE TABLE `trial_offer_rounds` (
  `offer_id` int(11) NOT NULL,
  `round_no` int(10) unsigned NOT NULL,
  `created_by` bigint(20) NOT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`offer_id`,`round_no`),
  CONSTRAINT `fk_trial_round_offer` FOREIGN KEY (`offer_id`) REFERENCES `trial_offers` (`id`),
  CONSTRAINT `ck_trial_round_identity` CHECK (`round_no` > 0 and `created_by` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
'trial_claims'=><<<'SQL'
CREATE TABLE `trial_claims` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `offer_id` int(11) NOT NULL,
  `round_no` int(10) unsigned NOT NULL,
  `user_row_id` int(11) NOT NULL,
  `userid` bigint(20) NOT NULL,
  `snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `dispatch_failed` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_trial_claim` (`offer_id`,`round_no`,`userid`),
  KEY `idx_trial_claim_user` (`userid`,`id`),
  CONSTRAINT `fk_trial_claim_round` FOREIGN KEY (`offer_id`, `round_no`) REFERENCES `trial_offer_rounds` (`offer_id`, `round_no`),
  CONSTRAINT `ck_trial_claim_identity` CHECK (`user_row_id` > 0 and `userid` > 0 and json_valid(`snapshot`)),
  CONSTRAINT `ck_trial_claim_dispatch_failed` CHECK (`dispatch_failed` in (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
];
$interaction=<<<'SQL'
CREATE TABLE `trial_interactions` (
  `update_id` bigint(20) unsigned NOT NULL,
  `user_row_id` int(11) NOT NULL,
  `offer_id` int(11) NOT NULL,
  `round_no` int(10) unsigned NOT NULL,
  `broadcast_id` bigint(20) unsigned DEFAULT NULL,
  `campaign_id` int(11) DEFAULT NULL,
  `stage_key` char(32) DEFAULT NULL,
  `observed_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`update_id`),
  KEY `idx_trial_interactions_offer` (`offer_id`,`round_no`,`user_row_id`),
  KEY `idx_trial_interactions_send` (`broadcast_id`,`user_row_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
$identity=<<<'SQL'
`actor` > 0 and `actor_row_id` > 0 and `mode` in ('campaign','coupon','segment','gift','topup','reward','broadcast') and (`subject_id` is null or `subject_id` > 0)
SQL;
$expanded=str_replace("'broadcast')","'broadcast','trial')",$identity);
$inspect=static function(mysqli $db) use($ddl,$interaction,$identity,$expanded): string {
    $base=$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('users','customer_segments','server_plans','server_info','server_config','service_effects') AND ENGINE='InnoDB'")->fetch_row();
    if ((int)$base[0]!==6) return 'incompatible';
    $present=0;
    foreach ($ddl as $table=>$expected) {
        $q=$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".$table."'");
        if ((int)$q->fetch_row()[0]===0) continue;
        $present++;
        $actual=$db->query('SHOW CREATE TABLE `'.$table.'`')->fetch_row()[1];
        $actual=preg_replace('/ AUTO_INCREMENT=[0-9]+/','',$actual);
        if ($actual!==$expected) return 'incompatible';
    }
    if ($present===0) return 'incompatible';
    if ($present!==count($ddl)) return 'partial';
    if ((int)$db->query('SELECT COUNT(*) FROM trial_offer_guard WHERE id=1')->fetch_row()[0]!==1) return 'incompatible';
    $bad=$db->query('SELECT o.id FROM trial_offers o LEFT JOIN trial_offer_rounds r ON r.offer_id=o.id AND r.round_no=o.current_round WHERE r.offer_id IS NULL LIMIT 1')->fetch_row();
    if ($bad) return 'incompatible';
    $draft=$db->query('SHOW CREATE TABLE promotion_admin_drafts');
    if (!$draft) return 'incompatible';
    $sql=$draft->fetch_row()[1];
    $has=static fn(string $predicate):bool=>str_contains($sql,'CONSTRAINT `ck_promotion_drafts_identity` CHECK ('.$predicate.')');
    if (!$has($identity) && !$has($expanded)) return 'incompatible';
    $exists=$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trial_interactions'")->fetch_row();
    if (!(int)$exists[0]) return $has($identity)?'before':'partial';
    if ($db->query('SHOW CREATE TABLE trial_interactions')->fetch_row()[1]!==$interaction) return 'incompatible';
    return $has($expanded)?'after':'partial';
};
return [
    'inspect'=>$inspect,
    'apply'=>static function(mysqli $db) use($interaction,$expanded,$inspect): void {
        $state=$inspect($db);
        if ($state==='after') return;
        if ($state!=='before') throw new RuntimeException('trial_schema_before_unproven');
        if (!$db->query($interaction) || !$db->query('ALTER TABLE promotion_admin_drafts
            DROP CONSTRAINT ck_promotion_drafts_identity,
            ADD CONSTRAINT ck_promotion_drafts_identity CHECK ('.$expanded.')'))
            throw new RuntimeException('trial_schema_write_failed');
        if ($inspect($db)!=='after') throw new RuntimeException('trial_schema_after_unproven');
    },
    'rollbackCompatible'=>static fn(mysqli $db): bool=>false,
];

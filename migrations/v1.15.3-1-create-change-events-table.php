<?php

declare(strict_types=1);

namespace Staatic\Vendor;

use wpdb;
use Staatic\WordPress\Migrations\AbstractMigration;

return new class extends AbstractMigration {
    public function up($wpdb): void
    {
        $this->query(
            $wpdb,
            "CREATE TABLE {$wpdb->prefix}staatic_change_events (
                id bigint(20) unsigned NOT NULL auto_increment,
                event_date datetime NOT NULL,
                event_type varchar(40) NOT NULL,
                entity_type varchar(40) NOT NULL,
                entity_sub_type varchar(40),
                entity_id bigint(20) unsigned NOT NULL,
                title text NOT NULL,
                url varchar(2083) NOT NULL,
                PRIMARY KEY (id),
                KEY event_date_id (event_date, id),
                KEY entity (entity_type, entity_sub_type, entity_id)
            ) {$wpdb->get_charset_collate()};"
        );
    }

    public function down($wpdb): void
    {
        $this->query($wpdb, "DROP TABLE IF EXISTS {$wpdb->prefix}staatic_change_events");
    }
};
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
            "CREATE TABLE {$wpdb->prefix}staatic_publication_queue (
                id bigint(20) unsigned NOT NULL auto_increment,
                queue_uuid char(36) NOT NULL,
                requested_mode varchar(20) NOT NULL,
                status varchar(20) NOT NULL DEFAULT 'queued',
                user_id bigint(20) unsigned,
                publication_uuid char(36),
                publication_type varchar(20),
                date_created datetime NOT NULL,
                date_started datetime,
                date_finished datetime,
                error text,
                PRIMARY KEY (id),
                UNIQUE KEY queue_uuid (queue_uuid),
                KEY status_id (status, id),
                KEY publication_uuid (publication_uuid)
            ) {$wpdb->get_charset_collate()};"
        );
    }

    public function down($wpdb): void
    {
        $this->query($wpdb, "DROP TABLE IF EXISTS {$wpdb->prefix}staatic_publication_queue");
    }
};
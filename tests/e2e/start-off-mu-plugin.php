<?php
/**
 * Turns the start off, so scenarios that check the screens with the start
 * off get them by default. Steps that need it on add the filter returning
 * true, which runs after this one.
 *
 * @package wpcom-migration
 */

add_filter( 'wpcom_migration_start_enabled', '__return_false' );

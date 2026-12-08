<?php
// phpcs:ignoreFile WordPress.DB.DirectDatabaseQuery.DirectQuery WordPress.DB.DirectDatabaseQuery.NoCaching WordPress.DB.PreparedSQL.InterpolatedNotPrepared
namespace EMEAccounting;

defined( 'ABSPATH' ) || exit;

/**
 * Register of volunteer compensations (vrijwilligersvergoedingen).
 *
 * One row = one compensation of one EME person for one activity. The persons
 * themselves stay in EME (we only store person_id and a name snapshot).
 * Ceilings/rates come from the EME VZW Helper settings; group/category linkage
 * is stored in eme_accounting_settings.
 */
class Volunteers {

    private static ?\EMEFileAttachments $attachments = null;

    public static function init(): void {
        add_action( 'wp_ajax_eme_accounting_save_vol',          [ __CLASS__, 'ajax_save' ] );
        add_action( 'wp_ajax_eme_accounting_confirm_vol',       [ __CLASS__, 'ajax_confirm' ] );
        add_action( 'wp_ajax_eme_accounting_delete_vol',        [ __CLASS__, 'ajax_delete' ] );
        add_action( 'wp_ajax_eme_accounting_import_vol_tasks',  [ __CLASS__, 'ajax_import_tasks' ] );
        add_action( 'wp_ajax_eme_accounting_del_vol_attachment', [ __CLASS__, 'ajax_delete_attachment' ] );
        add_action( 'wp_ajax_eme_accounting_list_vol',          [ __CLASS__, 'ajax_list' ] );
        add_action( 'wp_ajax_eme_accounting_list_vol_totals',   [ __CLASS__, 'ajax_list_totals' ] );
        add_action( 'wp_ajax_eme_accounting_snapselect_searchemeperson', [ __CLASS__, 'ajax_search_person' ] );
        add_action( 'admin_post_eme_accounting_export_vol',     [ __CLASS__, 'export_csv' ] );
        // Download/delete of vol attachments is proxied via Journal's shared
        // EMEFileAttachments download action to avoid double-hooking.

        $upload = wp_upload_dir();
        self::$attachments = new \EMEFileAttachments(
            $upload['basedir'] . '/eme-accounting',
            $upload['baseurl'] . '/eme-accounting'
        );
        self::$attachments->protect();
    }

    public static function get_attachments(): \EMEFileAttachments {
        return self::$attachments;
    }

    public static function comp_types(): array {
        return [
            'forfait'          => __( 'Forfaitaire vrijwilligersvergoeding', 'eme-accounting' ),
            'km'               => __( 'Kilometervergoeding (auto/fiets)', 'eme-accounting' ),
            'public_transport' => __( 'Verplaatsing openbaar vervoer (met bewijs)', 'eme-accounting' ),
            'cost_actual'      => __( 'Werkelijke kostenvergoeding (met bewijs)', 'eme-accounting' ),
        ];
    }

    public static function travel_modes(): array {
        return [
            'car'  => __( 'Auto', 'eme-accounting' ),
            'bike' => __( 'Fiets', 'eme-accounting' ),
        ];
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'emeacc_vol_comp';
    }

    private static function settings(): array {
        $vzw = \EMEVzw\Config::get();
        return wp_parse_args( get_option( 'eme_accounting_settings', [] ), [
            'vol_group_id'        => (int) ( $vzw->vol_group_id ?? 0 ),
            'vol_task_categories' => array_map( 'intval', (array) ( $vzw->vol_task_categories ?? [] ) ),
            'vol_recon_account_ids' => [],
        ] );
    }

    /* ------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------ */

    /** Ceilings from the VZW helper settings: [ 'day' => float, 'year' => float ] (0 = not set). */
    public static function limits(): array {
        $c = \EMEVzw\Config::get();
        return [ 'day' => (float) ( $c->vol_day_limit ?? 0 ), 'year' => (float) ( $c->vol_year_limit ?? 0 ) ];
    }

    /** Max kilometer rates from VZW helper settings (per km): [ 'car' => float, 'bike' => float ]. */
    public static function km_rates(): array {
        $c = \EMEVzw\Config::get();
        return [ 'car' => (float) ( $c->vol_km_rate_car ?? 0 ), 'bike' => (float) ( $c->vol_km_rate_bike ?? 0 ) ];
    }

    /** Yearly max for transport reimbursements (km + openbaar vervoer): 2000 * car km rate. */
    public static function transport_year_limit(): float {
        $rates = self::km_rates();
        return $rates['car'] > 0 ? round( 2000 * $rates['car'], 2 ) : 0.0;
    }

    private static function guard(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        if ( ! Capabilities::can_manage( 'volunteers' ) ) {
            wp_send_json_error( __( 'Geen toegang.', 'eme-accounting' ) );
        }
    }

    private static function valid_date( $d ): string {
        $d  = is_string( $d ) ? $d : '';
        $dt = \DateTime::createFromFormat( 'Y-m-d', $d );
        return ( $dt && $dt->format( 'Y-m-d' ) === $d ) ? $d : '';
    }

    private static function parse_amount( $v ): float {
        return round( (float) str_replace( ',', '.', (string) $v ), 2 );
    }

    private static function parse_km( $v ): float {
        return round( (float) str_replace( ',', '.', (string) $v ), 2 );
    }

    private static function money( float $v ): string {
        return '€ ' . number_format_i18n( $v, 2 );
    }

    private static function normalize_comp_type( $v ): string {
        $v = is_string( $v ) ? $v : 'forfait';
        return array_key_exists( $v, self::comp_types() ) ? $v : 'forfait';
    }

    private static function normalize_travel_mode( $v ): string {
        $v = is_string( $v ) ? $v : '';
        return array_key_exists( $v, self::travel_modes() ) ? $v : '';
    }

    /** For km rows the amount follows km * rate (rate capped at setting max); otherwise use the entered amount. */
    private static function compute_amount( string $comp_type, float $amount, string $travel_mode, float $km, $km_rate_in = null ): array {
        if ( $comp_type !== 'km' ) {
            return [ $amount, $travel_mode, $km > 0 ? $km : null, $km_rate_in !== null ? (float) $km_rate_in : null ];
        }
        $rates = self::km_rates();
        $max   = (float) ( $rates[ $travel_mode ] ?? 0.0 );
        $rate  = $km_rate_in !== null && $km_rate_in > 0 ? (float) $km_rate_in : $max;
        if ( $max > 0 && $rate > $max ) {
            $rate = $max;
        }
        return [ round( $km * $rate, 2 ), $travel_mode, $km, $rate ];
    }

    public static function type_label( string $comp_type, string $travel_mode = '' ): string {
        $types = self::comp_types();
        $label = $types[ $comp_type ] ?? $comp_type;
        if ( $comp_type === 'km' && $travel_mode ) {
            $modes = self::travel_modes();
            $label .= ' (' . ( $modes[ $travel_mode ] ?? $travel_mode ) . ')';
        }
        return $label;
    }

    /** Split a total in equal parts of whole cents (the first persons get the remaining cents). */
    public static function split_amount( float $total, int $n ): array {
        $cents = (int) round( $total * 100 );
        $base  = intdiv( $cents, $n );
        $rest  = $cents % $n;
        $out   = [];
        for ( $i = 0; $i < $n; $i++ ) {
            $out[] = ( $base + ( $i < $rest ? 1 : 0 ) ) / 100;
        }
        return $out;
    }

    private static function person_name( int $person_id ): string {
        $p = eme_get_person( $person_id );
        return $p ? trim( ( $p['firstname'] ?? '' ) . ' ' . ( $p['lastname'] ?? '' ) ) : '';
    }

    private static function person_email( int $person_id ): string {
        $p = eme_get_person( $person_id );
        return $p ? mb_substr( trim( (string) ( $p['email'] ?? '' ) ), 0, 190 ) : '';
    }
    /**
     * Warnings for a row that would be added/confirmed.
     * - forfait: day/year ceilings apply.
     * - km + public_transport: yearly transport ceiling applies (2000 * car km rate).
     * - cost_actual: no ceiling.
     */
    private static function limit_warnings( int $person_id, string $name, float $amount, string $date, string $comp_type = 'forfait', int $exclude_id = 0, string $travel_mode = '', float $km = 0.0, ?float $km_rate = null ): array {
        global $wpdb;
        if ( $amount <= 0 ) {
            return [];
        }
        $t   = self::table();
        $out = [];

        if ( $comp_type === 'km' ) {
            $rates = self::km_rates();
            $max   = (float) ( $rates[ $travel_mode ] ?? 0.0 );
            $rate  = $km_rate !== null && $km_rate > 0 ? $km_rate : $max;
            if ( $max <= 0 ) {
                $out[] = sprintf(
                    /* translators: 1 name */
                    __( '%1$s: geen maximumbedrag/km ingesteld voor dit vervoermiddel; het bedrag kan niet gecontroleerd worden.', 'eme-accounting' ),
                    $name
                );
            } elseif ( $rate - $max > 0.00001 ) {
                $out[] = sprintf(
                    /* translators: 1 name, 2 rate, 3 max */
                    __( '%1$s: tarief %2$s/km is hoger dan het maximum %3$s/km.', 'eme-accounting' ),
                    $name, number_format_i18n( $rate, 4 ), number_format_i18n( $max, 4 )
                );
            }
        }

        if ( $comp_type === 'km' || $comp_type === 'public_transport' ) {
            $year_limit = self::transport_year_limit();
            if ( $year_limit > 0 ) {
                $year  = (int) substr( $date, 0, 4 );
                $total = (float) $wpdb->get_var( $wpdb->prepare(
                    "SELECT COALESCE(SUM(amount),0) FROM $t WHERE status='confirmed' AND comp_type IN ('km','public_transport') AND person_id=%d AND start_date BETWEEN %s AND %s AND id<>%d",
                    $person_id, "$year-01-01", "$year-12-31", $exclude_id
                ) );
                if ( $total + $amount > $year_limit ) {
                    $out[] = sprintf(
                        /* translators: 1 name, 2 total that year, 3 year ceiling, 4 year */
                        __( '%1$s: %2$s verplaatsingsvergoedingen in %4$d, jaarmaximum is %3$s (2000 × km-tarief auto).', 'eme-accounting' ),
                        $name, self::money( $total + $amount ), self::money( $year_limit ), $year
                    );
                }
            }
            return $out;
        }

        if ( $comp_type !== 'forfait' ) {
            return [];
        }

        $lim = self::limits();
        if ( $lim['day'] > 0 ) {
            $day = (float) $wpdb->get_var( $wpdb->prepare(
                "SELECT COALESCE(SUM(amount),0) FROM $t WHERE status='confirmed' AND comp_type='forfait' AND person_id=%d AND start_date=%s AND id<>%d",
                $person_id, $date, $exclude_id
            ) );
            if ( $day + $amount > $lim['day'] ) {
                $out[] = sprintf(
                    /* translators: 1 name, 2 total that day, 3 day ceiling, 4 date */
                    __( '%1$s: %2$s op %4$s, dagplafond (forfait) is %3$s.', 'eme-accounting' ),
                    $name, self::money( $day + $amount ), self::money( $lim['day'] ), date_i18n( 'd/m/Y', strtotime( $date ) )
                );
            }
        }
        if ( $lim['year'] > 0 ) {
            $year  = (int) substr( $date, 0, 4 );
            $total = (float) $wpdb->get_var( $wpdb->prepare(
                "SELECT COALESCE(SUM(amount),0) FROM $t WHERE status='confirmed' AND comp_type='forfait' AND person_id=%d AND start_date BETWEEN %s AND %s AND id<>%d",
                $person_id, "$year-01-01", "$year-12-31", $exclude_id
            ) );
            if ( $total + $amount > $lim['year'] ) {
                $out[] = sprintf(
                    /* translators: 1 name, 2 total that year, 3 year ceiling, 4 year */
                    __( '%1$s: %2$s in %4$d, jaarplafond (forfait) is %3$s.', 'eme-accounting' ),
                    $name, self::money( $total + $amount ), self::money( $lim['year'] ), $year
                );
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * Queries
     * ------------------------------------------------------------------ */

    public static function year_totals( int $year, string $limit = '' ): array {
        global $wpdb;
        $t   = self::table();
        $sql = $wpdb->prepare(
            "SELECT person_id, MAX(person_name) AS person_name, MAX(person_email) AS person_email, COUNT(*) AS entries, SUM(amount) AS total
             FROM $t WHERE status='confirmed' AND comp_type='forfait' AND start_date BETWEEN %s AND %s
             GROUP BY person_id ORDER BY person_name",
            "$year-01-01", "$year-12-31"
        );
        if ( $limit ) {
            $sql .= " $limit";
        }
        return $wpdb->get_results( $sql );
    }

    public static function count_year_totals( int $year ): int {
        global $wpdb;
        $t = self::table();
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT person_id) FROM $t
             WHERE status='confirmed' AND comp_type='forfait' AND start_date BETWEEN %s AND %s",
            "$year-01-01", "$year-12-31"
        ) );
    }

    /** person_id => number of days on which the forfait day ceiling was exceeded. */
    public static function days_over_limit( int $year ): array {
        global $wpdb;
        $limit = self::limits()['day'];
        if ( $limit <= 0 ) {
            return [];
        }
        $t    = self::table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT person_id, COUNT(*) AS days FROM (
                SELECT person_id, start_date FROM $t
                WHERE status='confirmed' AND comp_type='forfait' AND start_date BETWEEN %s AND %s
                GROUP BY person_id, start_date HAVING SUM(amount) > %f
        ) d GROUP BY person_id",
            "$year-01-01", "$year-12-31", $limit
        ) );
        $out = [];
        foreach ( $rows as $r ) {
            $out[ (int) $r->person_id ] = (int) $r->days;
        }
        return $out;
    }

    public static function get_rows( int $year, string $status = '' ): array {
        global $wpdb;
        $t = self::table();
        $where = [ $wpdb->prepare( "start_date BETWEEN %s AND %s", "$year-01-01", "$year-12-31" ) ];
        if ( $status !== '' ) {
            $where[] = $wpdb->prepare( 'status=%s', $status );
        }
        return $wpdb->get_results( "SELECT * FROM $t WHERE " . implode( ' AND ', $where ) . " ORDER BY start_date DESC, person_name" );
    }

    /**
     * Build WHERE clauses from the fTable toolbar search (q[] + opt[]).
     * Only known field keys are accepted.
     */
    private static function search_where( array $q, array $opt ): array {
        global $wpdb;
        if ( ! $q || ! $opt || ! is_array( $q ) || ! is_array( $opt ) || count( $q ) !== count( $opt ) ) {
            return [];
        }
        $map = [
            'person_name'  => [ 'col' => 'person_name',  'like' => true ],
            'person_email' => [ 'col' => 'person_email', 'like' => true ],
            'label'        => [ 'col' => 'label',        'like' => true ],
            'notes'        => [ 'col' => 'notes',        'like' => true ],
            'comp_type'    => [ 'col' => 'comp_type',    'like' => false ],
            'travel_mode'  => [ 'col' => 'travel_mode',  'like' => false ],
            'status'       => [ 'col' => 'status',       'like' => false ],
        ];
        $out = [];
        foreach ( $opt as $i => $field ) {
            $val = $q[ $i ] ?? '';
            if ( is_array( $val ) ) {
                $val = implode( ',', array_map( 'strval', $val ) );
            }
            $val = trim( (string) $val );
            if ( $val === '' || ! isset( $map[ $field ] ) ) {
                continue;
            }
            $spec = $map[ $field ];
            if ( $spec['like'] ) {
                $out[] = $wpdb->prepare( "`{$spec['col']}` LIKE %s", '%' . $wpdb->esc_like( $val ) . '%' );
            } else {
                $out[] = $wpdb->prepare( "`{$spec['col']}` = %s", $val );
            }
        }
        return $out;
    }

    private static function filtered_where( array $args ): array {
        global $wpdb;
        $year  = (int) ( $args['year'] ?? current_time( 'Y' ) );
        $where = [ $wpdb->prepare( "start_date BETWEEN %s AND %s", "$year-01-01", "$year-12-31" ) ];

        $q   = (array) ( $args['q'] ?? [] );
        $opt = (array) ( $args['opt'] ?? [] );
        $where = array_merge( $where, self::search_where( $q, $opt ) );

        $has_status = false;
        foreach ( $opt as $i => $field ) {
            if ( $field === 'status' && trim( (string) ( $q[ $i ] ?? '' ) ) !== '' ) {
                $has_status = true;
                break;
            }
        }
        if ( ! $has_status ) {
            $where[] = "status='confirmed'";
        }
        return $where;
    }

    public static function count_filtered( array $args ): int {
        global $wpdb;
        $t     = self::table();
        $where = self::filtered_where( $args );
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE " . implode( ' AND ', $where ) );
    }

    public static function get_filtered( array $args, string $orderby = '', string $limit = '' ): array {
        global $wpdb;
        $t       = self::table();
        $where   = self::filtered_where( $args );
        $orderby = $orderby ?: 'ORDER BY start_date DESC, person_name ASC, id DESC';
        $sql     = "SELECT * FROM $t WHERE " . implode( ' AND ', $where ) . " $orderby";
        if ( $limit ) {
            $sql .= " $limit";
        }
        return $wpdb->get_results( $sql );
    }

    /** Which of $person_ids are member of the EME group (setting vol_group_id). */
    public static function persons_in_group( array $person_ids, int $group_id ): array {
        global $wpdb;
        $person_ids = array_values( array_filter( array_map( 'intval', $person_ids ) ) );
        if ( ! $group_id || ! $person_ids ) {
            return [];
        }
        $in = implode( ',', $person_ids );
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            'SELECT person_id FROM ' . EME_DB_PREFIX . EME_USERGROUPS_TBNAME . " WHERE group_id=%d AND person_id IN ($in)",
            $group_id
        ) ) );
    }

    /* ------------------------------------------------------------------
     * AJAX
     * ------------------------------------------------------------------ */

    public static function ajax_search_person(): void {
        global $wpdb;
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        if ( ! Capabilities::can_manage( 'volunteers' ) ) {
            wp_send_json_error( __( 'Geen toegang.', 'eme-accounting' ) );
        }
        $q = strtolower( eme_sanitize_request( $_REQUEST['q'] ?? '' ) );
        $pagesize = intval( $_REQUEST['pagesize'] ?? 20 );
        $mysql_pagesize = $pagesize+1;
        $page     = max( 1, intval( $_REQUEST['page'] ?? 1 ) );
        $start    = ( $page - 1 ) * $pagesize;

        if (!empty($q)) {
            $like = '%' . $wpdb->esc_like( $q ) . '%';
            $where = $wpdb->prepare("(lastname LIKE %s OR firstname LIKE %s OR email LIKE %s) AND status = %d", $like, $like, $like, EME_PEOPLE_STATUS_ACTIVE);
        } else {
            $where = $wpdb->prepare("status = %d", EME_PEOPLE_STATUS_ACTIVE);
        }

        $records = [];
        $total = 0;
        if ( function_exists( 'eme_get_persons' ) ) {
            $persons = eme_get_persons( '', $where, "LIMIT $start,$mysql_pagesize" );
            if ( is_array( $persons ) ) {
                foreach ( $persons as $p ) {
                    $id = (int) ( $p['person_id'] ?? 0 );
                    if ( ! $id ) {
                        continue;
                    }
                    $name = eme_format_full_name( $p['firstname'], $p['lastname'], $p['email'] ) . ' (' . $p['email'] . ')';
                    $records[] = [ 'id' => $id, 'text' => $name ];
                }
                $total = count( $records );
            }
        }
        wp_send_json( [ 'Records' => $records, 'TotalRecordCount' => $total ] );
    }

    public static function ajax_save(): void {
        global $wpdb;
        self::guard();
        $persons    = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $_POST['persons'] ?? [] ) ) ) ) ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $start      = self::valid_date( eme_sanitize_request( $_POST['start_date'] ?? '' ) ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $end        = self::valid_date( eme_sanitize_request( $_POST['end_date'] ?? '' ) ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $comp_type  = self::normalize_comp_type( eme_sanitize_request( $_POST['comp_type'] ?? 'forfait' ) ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $travel     = self::normalize_travel_mode( eme_sanitize_request( $_POST['travel_mode'] ?? '' ) ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $km         = self::parse_km( $_POST['km'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $km_rate_in = isset( $_POST['km_rate'] ) && $_POST['km_rate'] !== '' ? self::parse_amount( $_POST['km_rate'] ) : null; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $amount_in  = self::parse_amount( $_POST['amount'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $each       = ( $_POST['mode'] ?? 'split' ) === 'each';
        if ( ! $persons ) {
            wp_send_json_error( __( 'Kies minstens één persoon.', 'eme-accounting' ) );
        }
        if ( ! $start ) {
            wp_send_json_error( __( 'Geef een geldige begindatum op.', 'eme-accounting' ) );
        }
        if ( $end && $end < $start ) {
            wp_send_json_error( __( 'De einddatum ligt vóór de begindatum.', 'eme-accounting' ) );
        }
        if ( $comp_type === 'km' ) {
            if ( ! $travel ) {
                wp_send_json_error( __( 'Kies een vervoermiddel voor de kilometervergoeding.', 'eme-accounting' ) );
            }
            if ( $km <= 0 ) {
                wp_send_json_error( __( 'Geef een geldig aantal kilometer op.', 'eme-accounting' ) );
            }
        }
        $names = [];
        foreach ( $persons as $pid ) {
            $names[ $pid ] = self::person_name( $pid );
            if ( $names[ $pid ] === '' ) {
                wp_send_json_error( __( 'Onbekende persoon.', 'eme-accounting' ) );
            }
        }
        $rate_for_check = $km_rate_in;
        [ $amount, $travel_mode, $km_val, $km_rate ] = self::compute_amount( $comp_type, $amount_in, $travel, $km, $km_rate_in );
        if ( $amount <= 0 ) {
            wp_send_json_error( $comp_type === 'km'
                ? __( 'Het bedrag moet groter zijn dan 0. Geef een aantal km en een tarief op (of stel het maximumtarief in bij de instellingen).', 'eme-accounting' )
                : __( 'Het bedrag moet groter zijn dan 0.', 'eme-accounting' ) );
        }
        $amounts = $each ? array_fill( 0, count( $persons ), $amount ) : self::split_amount( $amount, count( $persons ) );
        $kms     = ( $comp_type === 'km' ) ? ( $each ? array_fill( 0, count( $persons ), $km_val ) : self::split_amount( (float) $km_val, count( $persons ) ) ) : array_fill( 0, count( $persons ), null );

        if ( empty( $_POST['force'] ) ) {
            $warnings = [];
            foreach ( $persons as $i => $pid ) {
                $warnings = array_merge( $warnings, self::limit_warnings( $pid, $names[ $pid ], $amounts[ $i ], $start, $comp_type, 0, $travel_mode, (float) ( $kms[ $i ] ?? 0 ), $rate_for_check ?? $km_rate ) );
            }
            if ( $warnings ) {
                wp_send_json_error( [ 'confirm' => $warnings ] );
            }
        }

        $label = mb_substr( (string) eme_sanitize_request( $_POST['label'] ?? '' ), 0, 150 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $new_ids = [];
        foreach ( $persons as $i => $pid ) {
            $wpdb->insert( self::table(), [
                'person_id'    => $pid,
                'person_name'  => mb_substr( $names[ $pid ], 0, 160 ),
                'person_email' => self::person_email( $pid ),
                'label'        => $label,
                'comp_type'    => $comp_type,
                'travel_mode'  => $comp_type === 'km' ? $travel_mode : '',
                'km'           => $comp_type === 'km' ? $kms[ $i ] : null,
                'km_rate'      => $comp_type === 'km' ? $km_rate : null,
                'start_date'   => $start,
                'end_date'     => $end ?: null,
                'amount'       => $amounts[ $i ],
                'status'       => 'confirmed',
                'created_by'   => get_current_user_id(),
            ] );
            $new_ids[] = (int) $wpdb->insert_id;
        }
        if ( $new_ids && ! empty( $_FILES['files'] ) && self::$attachments ) {
            self::$attachments->upload( $new_ids[0], 'vol', 'files' );
        }
        wp_send_json_success( [ 'count' => count( $persons ) ] );
    }

    public static function ajax_confirm(): void {
        global $wpdb;
        self::guard();
        $id         = (int) ( $_POST['id'] ?? 0 );
        $comp_type  = self::normalize_comp_type( eme_sanitize_request( $_POST['comp_type'] ?? 'forfait' ) ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $travel     = self::normalize_travel_mode( eme_sanitize_request( $_POST['travel_mode'] ?? '' ) ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $km         = self::parse_km( $_POST['km'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $km_rate_in = isset( $_POST['km_rate'] ) && $_POST['km_rate'] !== '' ? self::parse_amount( $_POST['km_rate'] ) : null; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $amount_in  = self::parse_amount( $_POST['amount'] ?? 0 ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $row        = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE id=%d AND status='proposed'", $id ) );
        if ( ! $row ) {
            wp_send_json_error( __( 'Ongeldige gegevens.', 'eme-accounting' ) );
        }
        if ( $comp_type === 'km' ) {
            if ( ! $travel ) {
                wp_send_json_error( __( 'Kies een vervoermiddel voor de kilometervergoeding.', 'eme-accounting' ) );
            }
            if ( $km <= 0 ) {
                wp_send_json_error( __( 'Geef een geldig aantal kilometer op.', 'eme-accounting' ) );
            }
        }
        $rate_for_check = $km_rate_in;
        [ $amount, $travel_mode, $km_val, $km_rate ] = self::compute_amount( $comp_type, $amount_in, $travel, $km, $km_rate_in );
        if ( $amount <= 0 ) {
            wp_send_json_error( $comp_type === 'km'
                ? __( 'Het bedrag moet groter zijn dan 0. Geef een aantal km en een tarief op (of stel het maximumtarief in bij de instellingen).', 'eme-accounting' )
                : __( 'Het bedrag moet groter zijn dan 0.', 'eme-accounting' ) );
        }
        if ( empty( $_POST['force'] ) ) {
            $warnings = self::limit_warnings( (int) $row->person_id, $row->person_name, $amount, $row->start_date, $comp_type, $id, $travel_mode, (float) ( $km_val ?? 0 ), $rate_for_check ?? $km_rate );
            if ( $warnings ) {
                wp_send_json_error( [ 'confirm' => $warnings ] );
            }
        }
        $wpdb->update( self::table(), [
            'amount'      => $amount,
            'status'      => 'confirmed',
            'comp_type'   => $comp_type,
            'travel_mode' => $comp_type === 'km' ? $travel_mode : '',
            'km'          => $comp_type === 'km' ? $km_val : null,
            'km_rate'     => $comp_type === 'km' ? $km_rate : null,
        ], [ 'id' => $id ], [ '%f', '%s', '%s', '%s', '%f', '%f' ], [ '%d' ] );
        if ( ! empty( $_FILES['files'] ) && self::$attachments ) {
            self::$attachments->upload( $id, 'vol', 'files' );
        }
        wp_send_json_success();
    }

    public static function ajax_delete(): void {
        global $wpdb;
        self::guard();
        $id  = (int) ( $_POST['id'] ?? 0 );
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, task_signup_id FROM ' . self::table() . ' WHERE id=%d', $id ) );
        if ( ! $row ) {
            wp_send_json_error( __( 'Niet gevonden.', 'eme-accounting' ) );
        }
        if ( $row->task_signup_id ) {
            $wpdb->update( self::table(), [ 'status' => 'ignored', 'amount' => 0 ], [ 'id' => $id ], [ '%s', '%f' ], [ '%d' ] );
        } else {
            if ( self::$attachments ) {
                self::$attachments->delete_all( $id, 'vol' );
            }
            $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
        }
        wp_send_json_success();
    }

    public static function ajax_delete_attachment(): void {
        self::guard();
        $type = isset( $_POST['type'] ) ? sanitize_key( $_POST['type'] ) : '';
        if ( $type !== 'vol' || ! self::$attachments ) {
            wp_send_json_error( 'Invalid attachment type.' );
        }
        self::$attachments->ajax_delete();
    }

    public static function ajax_download_attachment(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        if ( ! Capabilities::can_view( 'volunteers' ) ) {
            wp_die( 'Forbidden', '', [ 'response' => 403 ] );
        }
        $type = isset( $_GET['type'] ) ? sanitize_key( $_GET['type'] ) : '';
        if ( $type !== 'vol' || ! self::$attachments ) {
            wp_die( 'Invalid attachment type.', '', [ 'response' => 400 ] );
        }
        self::$attachments->ajax_download();
    }

    /* ------------------------------------------------------------------
     * AJAX: ftable list
     * ------------------------------------------------------------------ */
    public static function ajax_list(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        if ( ! Capabilities::can_view( 'volunteers' ) ) {
            wp_send_json_error( __( 'Geen toegang.', 'eme-accounting' ) );
        }
        header( 'Content-type: application/json; charset=utf-8' );

        $args = [
            'year' => isset( $_POST['year'] ) ? (int) $_POST['year'] : (int) current_time( 'Y' ),
            'q'    => eme_sanitize_request( $_POST['q'] ?? [] ), //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'opt'  => eme_sanitize_request( $_POST['opt'] ?? [] ), //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        ];

        $total   = self::count_filtered( $args );
        $limit   = function_exists( 'eme_get_ftable_limit' ) ? eme_get_ftable_limit() : '';
        $orderby = function_exists( 'eme_get_ftable_orderby' ) ? eme_get_ftable_orderby() : '';
        $rows    = self::get_filtered( $args, $orderby, $limit );
        $can_manage = Capabilities::can_manage( 'volunteers' );

        $records = [];
        foreach ( $rows as $r ) {
            $detail = '';
            if ( ( $r->comp_type ?? '' ) === 'km' && $r->km !== null ) {
                $detail = number_format_i18n( (float) $r->km, 2 ) . ' km × ' . number_format_i18n( (float) $r->km_rate, 4 ) . ' €';
            }
            $files = self::get_attachments()->get_links_html( (int) $r->id, 'vol', 'files' );
            $records[] = [
                'id'           => (int) $r->id,
                'person_id'    => (int) $r->person_id,
                'person_name'  => $r->person_name,
                'person_email' => $r->person_email ?? '',
                'label'        => $r->label,
                'start_date'   => $r->start_date,
                'end_date'     => $r->end_date,
                'amount'       => (float) $r->amount,
                'amount_fmt'   => self::money( (float) $r->amount ),
                'comp_type'    => $r->comp_type ?? 'forfait',
                'travel_mode'  => $r->travel_mode ?? '',
                'type_label'   => self::type_label( $r->comp_type ?? 'forfait', $r->travel_mode ?? '' ),
                'km'           => $r->km !== null ? (float) $r->km : null,
                'km_rate'      => $r->km_rate !== null ? (float) $r->km_rate : null,
                'detail'       => $detail,
                'status'       => $r->status,
                'source'       => $r->source ?? '',
                'notes'        => $r->notes ?? '',
                'files_html'   => $files,
                'can_manage'   => $can_manage,
            ];
        }

        print wp_json_encode( [ 'Result' => 'OK', 'Records' => $records, 'TotalRecordCount' => $total ] );
        wp_die();
    }

    public static function ajax_list_totals(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        if ( ! Capabilities::can_view( 'volunteers' ) ) {
            wp_send_json_error( __( 'Geen toegang.', 'eme-accounting' ) );
        }
        header( 'Content-type: application/json; charset=utf-8' );

        $year     = isset( $_POST['year'] ) ? (int) $_POST['year'] : (int) current_time( 'Y' );
        $limit    = function_exists( 'eme_get_ftable_limit' ) ? eme_get_ftable_limit() : '';
        $lim      = self::limits();
        $settings = self::settings();
        $over_day = self::days_over_limit( $year );
        $rows     = self::year_totals( $year, $limit );
        $group_id = (int) ( $settings['vol_group_id'] ?? 0 );
        $in_group = $group_id
            ? self::persons_in_group( array_map( fn( $r ) => (int) $r->person_id, $rows ), $group_id )
            : [];

        $records = [];
        foreach ( $rows as $r ) {
            $pid   = (int) $r->person_id;
            $total = (float) $r->total;
            $pct   = $lim['year'] > 0 ? (int) round( 100 * $total / $lim['year'] ) : null;
            $notes = [];
            if ( $lim['year'] > 0 && $total > $lim['year'] ) {
                $notes[] = __( 'Boven het jaarplafond (forfait)', 'eme-accounting' );
            }
            if ( ! empty( $over_day[ $pid ] ) ) {
                /* translators: %d number of days */
                $notes[] = sprintf( __( 'Boven het dagplafond op %d dag(en) (forfait)', 'eme-accounting' ), $over_day[ $pid ] );
            }
            if ( $group_id && ! in_array( $pid, $in_group, true ) ) {
                $notes[] = __( 'Niet in de vrijwilligersgroep', 'eme-accounting' );
            }
            $over  = ( $pct !== null && $pct > 100 ) || ! empty( $over_day[ $pid ] );
            $level = $over ? 'over' : ( $pct !== null && $pct >= 80 ? 'warn' : '' );

            $records[] = [
                'person_id'    => $pid,
                'person_name'  => $r->person_name,
                'person_email' => $r->person_email ?? '',
                'entries'      => (int) $r->entries,
                'total_fmt'    => self::money( $total ),
                'pct'          => $pct,
                'level'        => $level,
                'notes'        => implode( ' · ', $notes ),
            ];
        }

        print wp_json_encode( [ 'Result' => 'OK', 'Records' => $records, 'TotalRecordCount' => self::count_year_totals( $year ) ] );
        wp_die();
    }

    public static function ajax_import_tasks(): void {
        global $wpdb;
        self::guard();
        $settings = self::settings();
        $cats = array_filter( array_map( 'intval', (array) ( $settings['vol_task_categories'] ?? [] ) ) );
        if ( ! $cats ) {
            wp_send_json_error( __( 'Kies eerst in de Instellingen de event-categorieën waarvan taakinschrijvingen vrijwilligerswerk zijn.', 'eme-accounting' ) );
        }
        $from = self::valid_date( eme_sanitize_request( $_POST['from'] ?? '' ) ); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( ! $from ) {
            wp_send_json_error( __( 'Geef een geldige startdatum op.', 'eme-accounting' ) );
        }
        $find = implode( ' OR ', array_map( fn( $c ) => $wpdb->prepare( 'FIND_IN_SET(%d, e.event_category_ids)', $c ), $cats ) );
        $p    = EME_DB_PREFIX;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT s.id AS signup_id, s.person_id, t.name AS task_name, t.task_start, t.task_end, e.event_name, p.lastname, p.firstname, p.email
             FROM {$p}" . EME_TASK_SIGNUPS_TBNAME . " s
             JOIN {$p}" . EME_TASKS_TBNAME . " t ON t.task_id = s.task_id
             JOIN {$p}" . EME_EVENTS_TBNAME . " e ON e.event_id = s.event_id
             JOIN {$p}" . EME_PEOPLE_TBNAME . " p ON p.person_id = s.person_id
             WHERE s.signup_status = 1 AND t.task_start >= %s AND t.task_start < %s AND ($find)",
            $from . ' 00:00:00', current_time( 'mysql' )
        ) );
        $added = 0;
        foreach ( $rows as $r ) {
            $start = substr( (string) $r->task_start, 0, 10 );
            $end   = substr( (string) $r->task_end, 0, 10 );
            if ( ! $start || $start === '0000-00-00' ) {
                continue;
            }
            $ok = $wpdb->query( $wpdb->prepare(
                'INSERT IGNORE INTO ' . self::table() . ' (person_id, person_name, person_email, label, start_date, end_date, amount, status, task_signup_id, created_by)
                 VALUES (%d, %s, %s, %s, %s, %s, 0, %s, %d, %d)',
                $r->person_id,
                mb_substr( trim( $r->firstname . ' ' . $r->lastname ), 0, 160 ),
                mb_substr( trim( (string) $r->email ), 0, 190 ),
                mb_substr( eme_translate( $r->event_name ) . ' – ' . $r->task_name, 0, 150 ),
                $start,
                ( $end && $end !== $start ) ? $end : $start,
                'proposed',
                $r->signup_id,
                get_current_user_id()
            ) );
            $added += (int) $ok;
        }
        wp_send_json_success( [ 'count' => $added ] );
    }

    /* ------------------------------------------------------------------
     * CSV export
     * ------------------------------------------------------------------ */

    private static function csv_safe( string $v ): string {
        return preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v;
    }

    public static function export_csv(): void {
        if ( ! Capabilities::can_manage( 'volunteers' ) ) {
            wp_die( esc_html__( 'Geen toegang.', 'eme-accounting' ), 403 );
        }
        check_admin_referer( 'eme_accounting_export_vol' );
        $year = (int) ( $_GET['year'] ?? current_time( 'Y' ) );
        $rows = self::get_rows( $year, 'confirmed' );
        usort( $rows, fn( $a, $b ) => [ $a->person_name, $a->start_date ] <=> [ $b->person_name, $b->start_date ] );

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="vrijwilligersvergoedingen-' . $year . '.csv"' );
        $out = fopen( 'php://output', 'w' );
        fwrite( $out, "\xEF\xBB\xBF" );
        fputcsv( $out, [ 'Naam', 'E-mail', 'Soort', 'Omschrijving', 'Begindatum', 'Einddatum', 'Km', 'Tarief (EUR/km)', 'Bedrag (EUR)' ], ';', '"', '' );
        foreach ( $rows as $r ) {
            fputcsv( $out, [
                self::csv_safe( $r->person_name ),
                self::csv_safe( (string) ( $r->person_email ?? '' ) ),
                self::csv_safe( self::type_label( $r->comp_type ?? 'forfait', $r->travel_mode ?? '' ) ),
                self::csv_safe( $r->label ),
                $r->start_date,
                $r->end_date ?: '',
                $r->km !== null ? number_format( (float) $r->km, 2, ',', '' ) : '',
                $r->km_rate !== null ? number_format( (float) $r->km_rate, 4, ',', '' ) : '',
                number_format( (float) $r->amount, 2, ',', '' ),
            ], ';', '"', '' );
        }
        fclose( $out );
        exit;
    }
}

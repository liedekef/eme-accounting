<?php
// phpcs:ignoreFile WordPress.DB.DirectDatabaseQuery.DirectQuery WordPress.DB.DirectDatabaseQuery.NoCaching
namespace EMEAccounting;

defined( 'ABSPATH' ) || exit;

use EventsMadeEasy\ImapClient;

/**
 * Optional IMAP ingestion for Peppol documents forwarded by mail.
 *
 * Mails should contain the UBL XML and optionally a PDF. Documents are stored in
 * the same inbox table as the e-invoice.be API, keyed by a hash of the UBL XML.
 *
 * By default the mailbox is only ever read (EXAMINE, BODY.PEEK): nothing is
 * flagged or moved. When imap_delete_after_parse is enabled, messages whose
 * UBL XML attachments were all imported are flagged \Deleted and expunged.
 * Every run looks at the messages that arrived since twice the time since the
 * last successful check; imports are idempotent, so seeing a message again is
 * harmless and gives a one-off failure a second chance. A direct XML upload
 * covers the rest.
 */
class PeppolImap {

    const CRON_POLL = 'eme_accounting_peppol_imap_poll';
    const LOCK_NAME = 'emeacc_peppol_imap_poll_';

    /** Max XML files per upload request. */
    const MAX_UPLOAD_FILES = 20;

    public static function init(): void {
        add_action( 'wp_ajax_eme_accounting_peppol_mailbox_test', [ __CLASS__, 'ajax_test_connection' ] );
        add_action( 'wp_ajax_eme_accounting_peppol_mailbox_sync', [ __CLASS__, 'ajax_sync' ] );
        add_action( 'wp_ajax_eme_accounting_peppol_import_xml', [ __CLASS__, 'ajax_import_xml' ] );
        add_action( self::CRON_POLL, [ __CLASS__, 'poll' ] );

        if ( is_admin() || wp_doing_cron() ) {
            $settings = Peppol::get_settings();
            if ( self::is_available() && self::is_configured( $settings ) && ! empty( $settings['imap_enabled'] ) && ! wp_next_scheduled( self::CRON_POLL ) ) {
                wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::CRON_POLL );
            }
        }
    }

    public static function sync_cron(): void {
        $settings  = Peppol::get_settings();
        $enabled   = self::is_available() && self::is_configured( $settings ) && ! empty( $settings['imap_enabled'] );
        $scheduled = wp_next_scheduled( self::CRON_POLL );

        if ( $enabled && ! $scheduled ) {
            wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::CRON_POLL );
        } elseif ( ! $enabled && $scheduled ) {
            wp_clear_scheduled_hook( self::CRON_POLL );
        }
    }

    public static function is_available(): bool {
        return function_exists( 'stream_socket_client' ) && self::ensure_imap_client();
    }

    private static function ensure_imap_client(): bool {
        if ( class_exists( ImapClient::class ) ) {
            return true;
        }
        if ( ! defined( 'EME_PLUGIN_DIR' ) ) {
            return false;
        }

        $file = EME_PLUGIN_DIR . 'includes/class-imap.php';
        if ( ! file_exists( $file ) ) {
            return false;
        }
        require_once $file;
        return class_exists( ImapClient::class );
    }

    public static function is_configured( array $settings ): bool {
        return ! empty( $settings['imap_host'] )
            && ! empty( $settings['imap_username'] )
            && ! empty( $settings['imap_password'] );
    }

    public static function get_public_status(): array {
        $s = Peppol::get_settings();
        return [
            'available'      => self::is_available() ? 1 : 0,
            'enabled'        => (int) $s['imap_enabled'],
            'configured'     => self::is_configured( $s ) ? 1 : 0,
            'host'           => (string) $s['imap_host'],
            'port'           => (int) $s['imap_port'],
            'encryption'     => (string) $s['imap_encryption'],
            'username'       => (string) $s['imap_username'],
            'folder'         => (string) $s['imap_folder'],
            'max_messages'   => (int) $s['imap_max_messages'],
            'last_poll_at'   => (string) $s['imap_last_poll_at'],
            'last_poll_status' => (string) $s['imap_last_poll_status'],
        ];
    }

    public static function ajax_test_connection(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_manage_ajax( 'peppol' );

        $settings = Peppol::get_settings();
        if ( ! self::is_configured( $settings ) ) {
            wp_send_json_error( __( 'Vul eerst de IMAP-server, gebruiker en wachtwoord in.', 'eme-accounting' ) );
        }
        if ( ! self::is_available() ) {
            wp_send_json_error( __( 'De IMAP-client is niet beschikbaar op deze server.', 'eme-accounting' ) );
        }

        $client = self::open( $settings );
        if ( is_wp_error( $client ) ) {
            wp_send_json_error( $client->get_error_message() );
        }

        $messages = $client->message_count();
        $client->logout();

        wp_send_json_success( [
            'mailbox'  => self::mailbox_label( $settings ),
            'messages' => $messages,
        ] );
    }

    public static function ajax_sync(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_manage_ajax( 'peppol' );

        $result = self::poll( true );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }
        wp_send_json_success( [
            'summary' => $result,
            'status'  => self::get_public_status(),
        ] );
    }

    public static function poll( bool $manual = false ) {
        $settings = Peppol::get_settings();
        if ( ! self::is_configured( $settings ) ) {
            return $manual ? new \WP_Error( 'peppol_imap_no_settings', __( 'Geen IMAP-instellingen ingevuld.', 'eme-accounting' ) ) : [];
        }
        if ( ! $manual && empty( $settings['imap_enabled'] ) ) {
            return [];
        }
        if ( ! self::is_available() ) {
            $error = __( 'De interne IMAP-client is niet beschikbaar op deze server.', 'eme-accounting' );
            self::save_status( $error );
            return $manual ? new \WP_Error( 'peppol_imap_missing', $error ) : [];
        }

        $result = self::with_lock( static function () use ( $settings, $manual ) {
            return self::run_poll( $settings, $manual );
        } );

        // Cron has nobody to show an error to: it is stored as status instead.
        return ( is_wp_error( $result ) && ! $manual ) ? [] : $result;
    }

    /** One run at a time (cron or "sync now"): atomic MySQL named lock. */
    private static function with_lock( callable $fn ) {
        global $wpdb;
        $lock_name = self::LOCK_NAME . $wpdb->prefix;
        $got_lock  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
        if ( $got_lock != 1 ) {
            return new \WP_Error( 'peppol_imap_busy', __( 'Er loopt al een mailbox-synchronisatie.', 'eme-accounting' ) );
        }

        try {
            return $fn();
        } finally {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }

    /**
     * Start of the re-scan window: twice the time since the last successful
     * check (at least an hour), or 7 days back on the very first run.
     */
    public static function window_start( int $checked_at, int $now ): int {
        if ( $checked_at <= 0 || $checked_at > $now ) {
            return $now - 7 * DAY_IN_SECONDS;
        }
        return $checked_at - max( $now - $checked_at, HOUR_IN_SECONDS );
    }

    private static function run_poll( array $settings, bool $manual ): array|\WP_Error {
        $summary            = [ 'processed' => 0, 'skipped' => 0, 'errors' => 0, 'deleted' => 0 ];
        $delete_after_parse = ! empty( $settings['imap_delete_after_parse'] );
        $client             = self::open( $settings, $delete_after_parse );
        if ( is_wp_error( $client ) ) {
            self::save_status( $client->get_error_message() );
            return $manual ? $client : $summary;
        }

        try {
            $now   = time();
            $since = self::window_start( (int) ( $settings['imap_checked_at'] ?? 0 ), $now );

            // IMAP SINCE works on whole days and ignores time zones: ask for one
            // day too much, then filter on the exact arrival time.
            $ids = $client->search( [ 'SINCE "' . gmdate( 'd-M-Y', $since - DAY_IN_SECONDS ) . '"' ] );
            if ( $client->get_last_error() !== '' ) {
                self::save_status( $client->get_last_error() );
                return $manual ? new \WP_Error( 'peppol_imap_search', $client->get_last_error() ) : $summary;
            }

            $fresh = [];
            foreach ( $ids as $uid ) {
                $arrived = $client->fetch_internal_date( (int) $uid );
                if ( $arrived === null || $arrived >= $since ) { // unknown arrival time: process it
                    $fresh[] = (int) $uid;
                }
            }
            rsort( $fresh ); // newest first

            $limit     = max( 1, min( 100, (int) $settings['imap_max_messages'] ) );
            $to_delete = [];

            foreach ( array_slice( $fresh, 0, $limit ) as $uid ) {
                $result = self::process_message( $client, $uid );
                foreach ( $summary as $key => $value ) {
                    $summary[ $key ] = $value + (int) ( $result[ $key ] ?? 0 );
                }
                if ( $delete_after_parse && $result['processed'] > 0 && empty( $result['errors'] ) ) {
                    $to_delete[] = $uid;
                }
            }

            $deleted = 0;
            if ( $to_delete ) {
                $deleted = method_exists( $client, 'delete_messages' ) && $client->delete_messages( $to_delete ) ? count( $to_delete ) : 0;
                $summary['deleted'] = $deleted;
            }

            $status = $fresh
                ? sprintf(
                    /* translators: 1: processed, 2: skipped, 3: errors */
                    __( 'Verwerkt: %1$d, overgeslagen: %2$d, fouten: %3$d', 'eme-accounting' ),
                    $summary['processed'],
                    $summary['skipped'],
                    $summary['errors']
                )
                : __( 'Geen nieuwe berichten.', 'eme-accounting' );
            if ( $delete_after_parse ) {
                $status .= ' ' . sprintf(
                    /* translators: %d: number of deleted messages */
                    __( 'Verwijderd: %d.', 'eme-accounting' ),
                    $deleted
                );
                if ( count( $to_delete ) !== $deleted ) {
                    $status .= ' ' . sprintf(
                        /* translators: %d: number of messages that could not be deleted */
                        __( 'Niet verwijderd: %d.', 'eme-accounting' ),
                        count( $to_delete ) - $deleted
                    );
                }
            }
            // The scan itself succeeded: move the window, even if single
            // messages failed (they get a second chance in the next window).
            self::save_status( $status, $now );
        } finally {
            $client->logout();
        }

        return $summary;
    }

    /**
     * Import UBL XML files directly (invoice that did not come in through
     * Peppol or the mailbox, or a message that could not be processed).
     */
    public static function ajax_import_xml(): void {
        check_ajax_referer( 'eme_accounting_nonce', 'nonce' );
        Capabilities::require_manage_ajax( 'peppol' );

        $upload = $_FILES['xml_files'] ?? null; //phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
        if ( ! is_array( $upload ) || empty( $upload['tmp_name'] ) ) {
            wp_send_json_error( __( 'Geen bestanden ontvangen.', 'eme-accounting' ) );
        }

        $names  = (array) $upload['name'];
        $tmps   = (array) $upload['tmp_name'];
        $errors = (array) $upload['error'];

        $total  = [ 'processed' => 0, 'skipped' => 0, 'errors' => 0 ];
        $detail = [];
        if ( count( $tmps ) > self::MAX_UPLOAD_FILES ) {
            /* translators: %d: number of files */
            $detail[] = sprintf( __( 'Maximaal %d bestanden per keer: de rest is genegeerd.', 'eme-accounting' ), self::MAX_UPLOAD_FILES );
        }

        foreach ( array_slice( array_keys( $tmps ), 0, self::MAX_UPLOAD_FILES ) as $i ) {
            $name = sanitize_file_name( wp_unslash( (string) ( $names[ $i ] ?? '' ) ) );
            $name = $name !== '' ? $name : 'document.xml';
            $tmp  = (string) $tmps[ $i ];

            if ( (int) ( $errors[ $i ] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK || ! is_uploaded_file( $tmp ) ) {
                $total['errors']++;
                $detail[] = $name . ': ' . __( 'upload mislukt', 'eme-accounting' );
                continue;
            }
            if ( (int) filesize( $tmp ) > Peppol::MAX_XML ) {
                $total['errors']++;
                $detail[] = $name . ': ' . __( 'bestand is te groot', 'eme-accounting' );
                continue;
            }

            $xml    = (string) file_get_contents( $tmp );
            $result = self::import_attachments(
                [ [ 'name' => $name, 'mime' => 'application/xml', 'contents' => $xml ] ],
                gmdate( 'Y-m-d H:i:s' )
            );
            foreach ( $total as $key => $value ) {
                $total[ $key ] = $value + (int) ( $result[ $key ] ?? 0 );
            }
            $detail = array_merge( $detail, $result['detail'] );
        }

        wp_send_json_success( $total + [ 'detail' => array_slice( $detail, 0, 20 ) ] );
    }

    private static function process_message( ImapClient $client, int $uid ): array {
        $raw_header = (string) $client->fetch_header( $uid );
        $date    = (int) strtotime( self::header_value( $raw_header, 'Date' ) );
        $date    = $date > 0 ? gmdate( 'Y-m-d H:i:s', $date ) : gmdate( 'Y-m-d H:i:s' );

        $attachments = self::extract_attachments( $client, $uid, $raw_header );
        if ( $attachments === null ) {
            return [ 'processed' => 0, 'skipped' => 0, 'errors' => 1 ];
        }

        return self::import_attachments( $attachments, $date );
    }

    /**
     * Import the UBL XML attachments of one source (a mail or an upload).
     * Other attachments (PDF, ...) are ignored: the PDF is embedded in the UBL.
     * Idempotent.
     *
     * @param array[] $attachments Each: name, mime, contents.
     * @return array{processed:int, skipped:int, errors:int, detail:string[]}
     */
    private static function import_attachments( array $attachments, string $date ): array {
        $result = [ 'processed' => 0, 'skipped' => 0, 'errors' => 0, 'detail' => [] ];

        $xml_files = array_filter( $attachments, static fn ( array $file ): bool => self::is_xml_attachment( $file ) );
        if ( ! $xml_files ) {
            $result['skipped'] = 1;
            return $result;
        }

        foreach ( $xml_files as $xml_file ) {
            $meta = [
                // Peppol BIS has no document UUID: the same XML always maps to the same id.
                'id'         => 'imap-' . substr( hash( 'sha256', $xml_file['contents'] ), 0, 40 ),
                'state'      => 'RECEIVED',
                'created_at' => $date,
                'ubl_name'   => $xml_file['name'],
            ];

            $stored = Peppol::import_ubl( $xml_file['contents'], $meta );
            if ( is_wp_error( $stored ) ) {
                $result['errors']++;
                $result['detail'][] = $xml_file['name'] . ': ' . $stored->get_error_message();
            } else {
                $result['processed']++;
            }
        }

        return $result;
    }

    /* ------------------------------------------------------------------
     * IMAP transport
     * ------------------------------------------------------------------ */

    private static function open( array $settings, bool $write = false ) {
        $host = trim( (string) $settings['imap_host'] );
        $host = preg_replace( '#^[a-z]+://#i', '', $host );
        $host = trim( $host, "{} \t\n\r\0\x0B" );
        $host = str_replace( [ '{', '}' ], '', $host );

        $port = (int) $settings['imap_port'];
        if ( $port <= 0 || $port > 65535 ) {
            $port = 993;
        }

        $encryption = (string) $settings['imap_encryption'];
        if ( ! in_array( $encryption, [ 'ssl', 'tls', 'none' ], true ) ) {
            $encryption = 'ssl';
        }

        if ( ! self::ensure_imap_client() ) {
            return new \WP_Error( 'peppol_imap_missing', __( 'De interne IMAP-client is niet beschikbaar op deze server.', 'eme-accounting' ) );
        }

        $client = new ImapClient();
        if ( ! $client->connect( $host, $port, $encryption === 'none' ? '' : $encryption ) ) {
            return new \WP_Error( 'peppol_imap_connect', $client->get_last_error() ?: __( 'Kan geen verbinding maken met de IMAP-server.', 'eme-accounting' ) );
        }
        if ( ! $client->login( (string) $settings['imap_username'], (string) $settings['imap_password'] ) ) {
            $client->logout();
            return new \WP_Error( 'peppol_imap_login', $client->get_last_error() ?: __( 'IMAP-login mislukt.', 'eme-accounting' ) );
        }

        $folder = trim( (string) $settings['imap_folder'] ) ?: 'INBOX';
        if ( $client->open_mailbox( $folder, ! $write ) === false ) {
            $error = $client->get_last_error();
            $client->logout();
            return new \WP_Error( 'peppol_imap_folder', $error ?: __( 'Kan de IMAP-map niet openen.', 'eme-accounting' ) );
        }

        return $client;
    }

    private static function mailbox_label( array $settings ): string {
        return (string) $settings['imap_username'] . '@' . (string) $settings['imap_host'] . '/' . ( (string) $settings['imap_folder'] ?: 'INBOX' );
    }

    /** @param int|null $checked_at Set only after a scan that succeeded: it moves the re-scan window. */
    private static function save_status( string $status, ?int $checked_at = null ): void {
        $settings = Peppol::get_settings();
        $settings['imap_last_poll_at']     = gmdate( 'Y-m-d H:i:s' );
        $settings['imap_last_poll_status'] = mb_substr( $status, 0, 255 );
        if ( $checked_at !== null ) {
            $settings['imap_checked_at'] = $checked_at;
        }
        Peppol::update_settings( $settings );
    }

    /* ------------------------------------------------------------------
     * MIME
     * ------------------------------------------------------------------ */

    private static function extract_attachments( ImapClient $client, int $msgno, string $raw_header ): ?array {
        $structure = $client->fetch_structure( $msgno );
        if ( $structure === null ) {
            return null;
        }

        $out = [];
        foreach ( $structure as $section => $info ) {
            $part_header = $client->fetch_section( $msgno, $section . '.MIME' );
            if ( $part_header === null || trim( $part_header ) === '' ) {
                $part_header = $raw_header;
            }

            $mime = strtolower( (string) ( $info['mimetype'] ?? '' ) );
            if ( $mime === '' ) {
                $mime = self::content_type( $part_header );
            }
            if ( $mime === '' ) {
                $mime = 'application/octet-stream';
            }

            $name = self::content_disposition_filename( $part_header );
            if ( $name === '' ) {
                $name = self::content_type_param( $part_header, 'name' );
            }
            $name = trim( basename( str_replace( '\\', '/', rawurldecode( self::decode_header_value( $name ) ) ) ) );

            // Only the UBL XML matters (a PDF is embedded in it): don't download other parts.
            if ( ! self::is_xml_attachment( [ 'name' => $name, 'mime' => $mime ] ) ) {
                continue;
            }

            $body = $client->fetch_section( $msgno, (string) $section );
            if ( ! is_string( $body ) || $body === '' ) {
                continue;
            }

            $encoding = strtolower( self::header_value( $part_header, 'Content-Transfer-Encoding' ) );
            $body     = self::decode_transfer( $body, $encoding );
            if ( $body === '' ) {
                continue;
            }

            if ( strlen( $body ) > 10485760 ) {
                continue;
            }

            if ( $name === '' ) {
                $name = 'document.xml';
            }

            $out[] = [
                'name'     => $name,
                'mime'     => $mime,
                'contents' => $body,
            ];
        }

        return $out;
    }

    private static function header_value( string $headers, string $name ): string {
        $headers = str_replace( "\r\n", "\n", $headers );
        $headers = preg_replace( "/\n[ \t]+/", ' ', $headers );
        if ( preg_match( '/^' . preg_quote( $name, '/' ) . ':\s*(.*)$/mi', (string) $headers, $m ) ) {
            return trim( $m[1] );
        }
        return '';
    }

    private static function decode_header_value( string $value ): string {
        if ( $value === '' ) {
            return '';
        }
        if ( function_exists( 'iconv_mime_decode' ) ) {
            $decoded = iconv_mime_decode( $value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8' );
            if ( is_string( $decoded ) && $decoded !== '' ) {
                return $decoded;
            }
        }
        return $value;
    }

    private static function content_type( string $headers ): string {
        $value = self::header_value( $headers, 'Content-Type' );
        if ( $value === '' ) {
            return '';
        }
        $value = trim( explode( ';', $value, 2 )[0] );
        return strtolower( $value );
    }

    private static function content_type_param( string $headers, string $name ): string {
        $value = self::header_value( $headers, 'Content-Type' );
        $param = self::header_param( $value, $name );
        if ( $param === '' ) {
            $param = self::header_param( $value, $name . '*' );
            if ( $param !== '' && str_contains( $param, "''" ) ) {
                $param = substr( $param, strpos( $param, "''" ) + 2 );
            }
        }
        return $param;
    }

    private static function content_disposition_filename( string $headers ): string {
        $value = self::header_value( $headers, 'Content-Disposition' );
        $name  = self::header_param( $value, 'filename' );
        if ( $name === '' ) {
            $name = self::header_param( $value, 'filename*' );
            if ( $name !== '' && str_contains( $name, "''" ) ) {
                $name = substr( $name, strpos( $name, "''" ) + 2 );
            }
        }
        return $name;
    }

    private static function header_param( string $header, string $name ): string {
        if ( $header === '' ) {
            return '';
        }
        $pattern = '/(?:^|;)\s*' . preg_quote( $name, '/' ) . '\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^;\s]+))/i';
        if ( preg_match( $pattern, $header, $m ) ) {
            $value = $m[1] !== '' ? stripcslashes( $m[1] ) : $m[2];
            return rawurldecode( $value );
        }
        return '';
    }

    private static function decode_transfer( string $body, string $encoding ): string {
        if ( $encoding === 'base64' ) {
            $decoded = base64_decode( $body, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
            return is_string( $decoded ) ? $decoded : '';
        }
        if ( $encoding === 'quoted-printable' ) {
            return quoted_printable_decode( $body );
        }
        return $body;
    }

    private static function is_xml_attachment( array $file ): bool {
        $name = strtolower( (string) ( $file['name'] ?? '' ) );
        $mime = strtolower( (string) ( $file['mime'] ?? '' ) );
        return pathinfo( $name, PATHINFO_EXTENSION ) === 'xml' || in_array( $mime, [ 'application/xml', 'text/xml' ], true );
    }
}

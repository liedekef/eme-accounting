<?php
namespace EMEAccounting;

defined( 'ABSPATH' ) || exit;

/**
 * Belgian structured communication ("gestructureerde mededeling"): 12 digits,
 * optionally formatted as +++123/4567/89002+++. The last two digits are the
 * remainder of the first ten digits modulo 97; a remainder of 0 is written as
 * 97.
 */
class StructuredReference {

    /**
     * Return the 12 digits of a valid structured communication, or '' when the
     * reference is free text or fails the modulo 97 check.
     */
    public static function digits( string $reference ): string {
        $digits = (string) preg_replace( '/\D/', '', $reference );
        if ( strlen( $digits ) !== 12
            || ! preg_match( '/^[\d\s+\/.-]+$/', $reference )
            || ! self::valid( $digits ) ) {
            return '';
        }

        return $digits;
    }

    /**
     * Return the formatted +++...+++ reference, or '' when it is not a valid
     * structured communication.
     */
    public static function formatted( string $reference ): string {
        return self::format( self::digits( $reference ) );
    }

    private static function valid( string $digits ): bool {
        if ( strlen( $digits ) !== 12 || ! ctype_digit( $digits ) ) {
            return false;
        }

        $mod = 0;
        for ( $i = 0; $i < 10; $i++ ) {
            $mod = ( $mod * 10 + (int) $digits[ $i ] ) % 97;
        }
        if ( $mod === 0 ) {
            $mod = 97;
        }

        return $mod === (int) substr( $digits, 10, 2 );
    }

    private static function format( string $digits ): string {
        $digits = substr( (string) preg_replace( '/\D/', '', $digits ), 0, 12 );
        if ( strlen( $digits ) !== 12 ) {
            return '';
        }
        return '+++' . substr( $digits, 0, 3 ) . '/' . substr( $digits, 3, 4 ) . '/' . substr( $digits, 7, 5 ) . '+++';
    }
}

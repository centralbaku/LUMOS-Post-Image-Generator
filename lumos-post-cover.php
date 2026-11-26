<?php
/**
 * Plugin Name: LUMOS Post Image Generator
 * Plugin URI:  https://github.com/centralbaku/LUMOS-Post-Image-Generator
 * Description: Auto-generates a 4K (3840x2160) featured image with the post title on a random background, plus a 1200x630 social share (Open Graph) image.
 * Version:     1.1.0
 * Author:      Lumos
 * Update URI:  https://github.com/centralbaku/LUMOS-Post-Image-Generator
 * Requires PHP: 7.4
 * License:     GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'LPC_VERSION', '1.1.0' );
require_once __DIR__ . '/updater.php';
Lumos_Post_Cover_Updater::init( __FILE__, LPC_VERSION );

final class Lumos_Post_Cover {

    const META_GEN   = '_lpc_generated';   // attachment id of our 4K image
    const META_TITLE = '_lpc_title';       // title used for last generation
    const META_OG    = '_lpc_og_url';      // URL of our 1200x630 image
    const FONT_URL   = 'https://github.com/google/fonts/raw/main/ofl/unbounded/Unbounded%5Bwght%5D.ttf';

    /** Background palettes: [from, to, accent] */
    private static $palettes = [
        [ '0f2027', '2c5364', '00c6ff' ],
        [ '141e30', '243b55', 'f7b733' ],
        [ '232526', '414345', 'ff512f' ],
        [ '1d2b64', '0b8793', 'f8cdda' ],
        [ '3a1c71', 'd76d77', 'ffaf7b' ],
        [ '0b486b', 'f56217', 'ffffff' ],
        [ '000428', '004e92', '56ccf2' ],
        [ '42275a', '734b6d', 'f2c94c' ],
        [ '093028', '237a57', 'a8e063' ],
        [ '200122', '6f0000', 'ffb347' ],
    ];

    const OPTION = 'lpc_settings';

    /** Saved settings merged with defaults. Sizes are in px at 4K width. */
    public static function settings() {
        $o = wp_parse_args( (array) get_option( self::OPTION, [] ), [
            'font_size'   => 220,
            'font_weight' => 'Bold',
            'text_case'   => 'none',   // none | upper | lower | title
            'align'       => 'left',   // left | center | right
            'valign'      => 'middle', // top | middle | bottom
            'margin_x'    => 8,        // % of width
            'margin_y'    => 12,       // % of height
            'line_height' => 120,      // percent of font size
            'text_color'  => '#ffffff',
            'shadow'      => 1,
            'accent_bar'  => 1,
            'logo_id'     => 0,
            'logo_size'   => 180,      // logo height in px at 4K
            'logo_pos'    => 'bottom-left',
            'logo2_id'    => 0,        // second image: logo, QR code...
            'logo2_size'  => 300,
            'logo2_pos'   => 'bottom-right',
            'logo2_bg'    => 0,        // white card behind it (QR codes)
            'show_site'   => 1,        // site name text when no logo
            'site_size'   => 70,
            'overlay'     => 45,
            'accent'      => '',
            'bg_images'   => [],
        ] );
        $o['bg_images'] = array_filter( array_map( 'intval', (array) $o['bg_images'] ) );
        return $o;
    }

    /** Available font weights = files in /fonts named Unbounded-<Weight>.ttf */
    public static function weights() {
        $out = [];
        foreach ( (array) glob( __DIR__ . '/fonts/*-*.ttf' ) as $f ) {
            $w = preg_replace( '/^.*-([A-Za-z]+)\.ttf$/', '$1', $f );
            $out[ $w ] = $f;
        }
        $order = array_flip( [ 'Thin', 'ExtraLight', 'Light', 'Regular', 'Medium', 'SemiBold', 'Bold', 'ExtraBold', 'Black' ] );
        uksort( $out, function ( $a, $b ) use ( $order ) { return ( $order[ $a ] ?? 50 ) <=> ( $order[ $b ] ?? 50 ); } );
        return $out;
    }

    private static function apply_case( $t, $mode ) {
        $mb = function_exists( 'mb_strtoupper' );
        switch ( $mode ) {
            case 'upper': return $mb ? mb_strtoupper( $t ) : strtoupper( $t );
            case 'lower': return $mb ? mb_strtolower( $t ) : strtolower( $t );
            case 'title': return $mb ? mb_convert_case( $t, MB_CASE_TITLE ) : ucwords( strtolower( $t ) );
        }
        return $t;
    }

    /**
     * Loads a logo as a GD image. SVG is rasterised with Imagick when the server supports it,
     * otherwise a PNG copy made by the browser on the settings page (<file>.lpc.png) is used.
     */
    public static function load_logo( $path, $target_h ) {
        if ( ! $path || ! is_readable( $path ) ) return false;
        if ( ! preg_match( '/\.svgz?$/i', $path ) ) return @imagecreatefromstring( file_get_contents( $path ) );

        if ( class_exists( 'Imagick' ) && Imagick::queryFormats( 'SVG' ) ) {
            try {
                $im = new Imagick();
                $im->setBackgroundColor( new ImagickPixel( 'transparent' ) );
                $im->pingImage( $path );
                $nh = max( 1, $im->getImageHeight() );
                $im->clear();
                // Render at ~2x the needed height for crisp edges.
                $im->setResolution( 72 * max( 1, ( 2 * $target_h ) / $nh ), 72 * max( 1, ( 2 * $target_h ) / $nh ) );
                $im->setBackgroundColor( new ImagickPixel( 'transparent' ) );
                $im->readImage( $path );
                $im->setImageFormat( 'png32' );
                $gd = @imagecreatefromstring( $im->getImageBlob() );
                $im->clear();
                if ( $gd ) return $gd;
            } catch ( Exception $e ) { /* fall through to PNG copy */ }
        }
        $png = $path . '.lpc.png';
        return is_readable( $png ) ? @imagecreatefromstring( file_get_contents( $png ) ) : false;
    }

    /** Full-size original (WP keeps a 2560px "-scaled" copy as the attached file). */
    public static function bg_path( $id ) {
        $p = function_exists( 'wp_get_original_image_path' ) ? wp_get_original_image_path( $id ) : '';
        return ( $p && is_readable( $p ) ) ? $p : get_attached_file( $id );
    }

    public static function init() {
        if ( is_admin() ) require_once __DIR__ . '/admin.php';
        add_action( 'save_post', [ __CLASS__, 'on_save' ], 20, 3 );
        add_action( 'wp_head', [ __CLASS__, 'og_tags' ], 1 );
        add_filter( 'post_row_actions', [ __CLASS__, 'row_action' ], 10, 2 );
        add_action( 'admin_post_lpc_regen', [ __CLASS__, 'handle_regen' ] );
        // Integrations with common SEO plugins.
        add_filter( 'wpseo_opengraph_image', [ __CLASS__, 'filter_og' ] );
        add_filter( 'wpseo_twitter_image', [ __CLASS__, 'filter_og' ] );
        add_filter( 'rank_math/opengraph/facebook/image', [ __CLASS__, 'filter_og' ] );
        add_filter( 'rank_math/opengraph/twitter/image', [ __CLASS__, 'filter_og' ] );
    }

    /* ------------------------------------------------------------ triggers */

    public static function on_save( $post_id, $post, $update ) {
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) return;
        if ( 'post' !== $post->post_type ) return;
        if ( in_array( $post->post_status, [ 'auto-draft', 'trash' ], true ) ) return;

        $title = trim( wp_strip_all_tags( $post->post_title ) );
        if ( '' === $title ) return;

        $thumb = (int) get_post_thumbnail_id( $post_id );
        $ours  = (int) get_post_meta( $post_id, self::META_GEN, true );

        // User picked their own featured image: leave it alone.
        if ( $thumb && $thumb !== $ours ) return;
        // Already generated for this exact title.
        if ( $thumb && $thumb === $ours && get_post_meta( $post_id, self::META_TITLE, true ) === $title ) return;

        self::generate( $post_id, $title );
    }

    public static function row_action( $actions, $post ) {
        if ( 'post' === $post->post_type && current_user_can( 'edit_post', $post->ID ) ) {
            $url = wp_nonce_url( admin_url( 'admin-post.php?action=lpc_regen&post=' . $post->ID ), 'lpc_regen_' . $post->ID );
            $actions['lpc_regen'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'New cover image' ) . '</a>';
        }
        return $actions;
    }

    public static function handle_regen() {
        $id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
        check_admin_referer( 'lpc_regen_' . $id );
        if ( ! current_user_can( 'edit_post', $id ) ) wp_die( 'Not allowed' );
        $title = trim( wp_strip_all_tags( get_the_title( $id ) ) );
        if ( $title ) self::generate( $id, $title, true );
        wp_safe_redirect( wp_get_referer() ?: admin_url( 'edit.php' ) );
        exit;
    }

    /* ---------------------------------------------------------- generation */

    public static function generate( $post_id, $title, $force_replace = false ) {
        if ( ! function_exists( 'imagecreatetruecolor' ) ) return false;
        $font = self::font();
        if ( ! $font ) return false;

        @set_time_limit( 120 );
        @ini_set( 'memory_limit', '512M' );

        $seed    = mt_rand();
        $site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        $up      = wp_upload_dir();
        if ( ! empty( $up['error'] ) ) return false;
        $slug    = sanitize_title( $title ) ?: 'post';
        $slug    = substr( $slug, 0, 60 );
        $base    = 'cover-' . $post_id . '-' . $slug . '-' . substr( md5( $seed ), 0, 6 );
        $file4k  = trailingslashit( $up['path'] ) . $base . '.jpg';
        $fileog  = trailingslashit( $up['path'] ) . $base . '-og.jpg';

        // Pick one of the user's background images at random (same one for both sizes).
        $o   = self::settings();
        $ids = array_values( array_filter( array_map( 'intval', $o['bg_images'] ), 'wp_attachment_is_image' ) );
        $o['bg_file'] = $ids ? self::bg_path( $ids[ array_rand( $ids ) ] ) : '';
        $o['logo_file']  = $o['logo_id'] ? self::bg_path( (int) $o['logo_id'] ) : '';
        $o['logo2_file'] = $o['logo2_id'] ? self::bg_path( (int) $o['logo2_id'] ) : '';

        // Same seed => same background on both sizes.
        if ( ! self::render( 3840, 2160, $title, $site, $font, $seed, $file4k, 90, $o ) ) return false;
        self::render( 1200, 630, $title, $site, $font, $seed, $fileog, 85, $o );

        require_once ABSPATH . 'wp-admin/includes/image.php';
        $att_id = wp_insert_attachment( [
            'post_mime_type' => 'image/jpeg',
            'post_title'     => $title,
            'post_status'    => 'inherit',
        ], $file4k, $post_id );
        if ( is_wp_error( $att_id ) || ! $att_id ) return false;
        update_post_meta( $att_id, '_wp_attachment_image_alt', $title );
        // Keep the real 4K file: stop WP from swapping in a 2560px "-scaled" copy.
        add_filter( 'big_image_size_threshold', '__return_false', 99 );
        wp_update_attachment_metadata( $att_id, wp_generate_attachment_metadata( $att_id, $file4k ) );
        remove_filter( 'big_image_size_threshold', '__return_false', 99 );

        // Remove our previous generated image, if any.
        $old = (int) get_post_meta( $post_id, self::META_GEN, true );
        if ( $old && $old !== $att_id ) {
            $old_og = get_post_meta( $old, '_lpc_og_file', true );
            if ( $old_og && file_exists( $old_og ) ) @unlink( $old_og );
            wp_delete_attachment( $old, true );
        }
        update_post_meta( $att_id, '_lpc_og_file', $fileog );

        set_post_thumbnail( $post_id, $att_id );
        $og_url = trailingslashit( $up['url'] ) . basename( $fileog );
        $prev_og = get_post_meta( $post_id, self::META_OG, true );
        update_post_meta( $post_id, self::META_GEN, $att_id );
        update_post_meta( $post_id, self::META_TITLE, $title );
        update_post_meta( $post_id, self::META_OG, $og_url );

        // Lumos SEO plugin: fill its og:image field unless the user set a custom one.
        $lumos = get_post_meta( $post_id, '_lumos_og_image', true );
        if ( ! $lumos || $lumos === $prev_og ) update_post_meta( $post_id, '_lumos_og_image', $og_url );

        return $att_id;
    }

    /** Draws one image and saves it as JPEG. */
    public static function render( $w, $h, $title, $site, $font, $seed, $dest, $quality, $o = null ) {
        $o = $o ?: self::settings();
        mt_srand( $seed );
        $im = imagecreatetruecolor( $w, $h );
        if ( ! $im ) return false;
        imagealphablending( $im, true );
        imageantialias( $im, true );

        $p      = self::$palettes[ mt_rand( 0, count( self::$palettes ) - 1 ) ];
        $from   = self::rgb( $p[0] );
        $to     = self::rgb( $p[1] );
        $accent = self::rgb( ltrim( $o['accent'], '#' ) ?: $p[2] );
        $s      = $w / 3840; // scale factor

        // 0) User background photo (cover-cropped) + darkening overlay.
        $bg = ! empty( $o['bg_file'] ) && is_readable( $o['bg_file'] ) ? @imagecreatefromstring( file_get_contents( $o['bg_file'] ) ) : false;
        if ( $bg ) {
            $bw = imagesx( $bg ); $bh = imagesy( $bg );
            $scale = max( $w / $bw, $h / $bh );
            $cw = (int) ( $w / $scale ); $ch = (int) ( $h / $scale );
            imagecopyresampled( $im, $bg, 0, 0, (int) ( ( $bw - $cw ) / 2 ), (int) ( ( $bh - $ch ) / 2 ), $w, $h, $cw, $ch );
            $dark = (int) round( 127 - 127 * min( 100, max( 0, (int) $o['overlay'] ) ) / 100 );
            imagefilledrectangle( $im, 0, 0, $w, $h, imagecolorallocatealpha( $im, 0, 0, 0, $dark ) );
        } else {

        // 1) Diagonal gradient (drawn as vertical stripes blended with vertical gradient).
        $angle = mt_rand( 0, 1 );
        for ( $x = 0; $x < $w; $x += 2 ) {
            $t = $angle ? $x / $w : 1 - $x / $w;
            $c = imagecolorallocate( $im,
                (int) ( $from[0] + ( $to[0] - $from[0] ) * $t ),
                (int) ( $from[1] + ( $to[1] - $from[1] ) * $t ),
                (int) ( $from[2] + ( $to[2] - $from[2] ) * $t ) );
            imagefilledrectangle( $im, $x, 0, $x + 1, $h, $c );
        }

        // 2) Random decoration style.
        $style = mt_rand( 0, 3 );
        $n = mt_rand( 8, 18 );
        for ( $i = 0; $i < $n; $i++ ) {
            $col = mt_rand( 0, 2 ) ? $accent : [ 255, 255, 255 ];
            $a   = mt_rand( 100, 120 ); // 127 = transparent
            $c   = imagecolorallocatealpha( $im, $col[0], $col[1], $col[2], $a );
            $cx  = mt_rand( -200, 4040 ) * $s;
            $cy  = mt_rand( -200, 2360 ) * $s;
            $r   = mt_rand( 150, 1400 ) * $s;
            switch ( $style ) {
                case 0: // bubbles
                    imagefilledellipse( $im, (int) $cx, (int) $cy, (int) $r, (int) $r, $c );
                    break;
                case 1: // rings
                    imagesetthickness( $im, max( 2, (int) ( mt_rand( 8, 40 ) * $s ) ) );
                    imagearc( $im, (int) $cx, (int) $cy, (int) $r, (int) $r, 0, 360, $c );
                    break;
                case 2: // diagonal bands
                    $bw = mt_rand( 60, 500 ) * $s;
                    imagefilledpolygon( $im, self::pts( [ $cx, 0, $cx + $bw, 0, $cx + $bw - $h, $h, $cx - $h, $h ] ), $c );
                    break;
                default: // triangles
                    imagefilledpolygon( $im, self::pts( [
                        $cx, $cy - $r / 2,
                        $cx + $r / 2, $cy + $r / 2,
                        $cx - $r / 2, $cy + $r / 2,
                    ] ), $c );
            }
        }
        imagesetthickness( $im, 1 );
        } // end generated background

        // 3) Dark vignette at bottom for text legibility.
        for ( $y = 0; $y < $h; $y += 4 ) {
            $a = (int) ( 127 - 70 * ( $y / $h ) );
            imagefilledrectangle( $im, 0, $y, $w, $y + 3, imagecolorallocatealpha( $im, 0, 0, 0, max( 0, min( 127, $a ) ) ) );
        }

        // 4) Title text, wrapped and auto-sized.
        $weights = self::weights();
        $tfont   = $weights[ $o['font_weight'] ] ?? $font;
        $title   = self::apply_case( $title, $o['text_case'] );
        $tc      = self::rgb( ltrim( $o['text_color'] ?: '#ffffff', '#' ) );
        $white   = imagecolorallocate( $im, 255, 255, 255 );
        $tcol    = imagecolorallocate( $im, $tc[0], $tc[1], $tc[2] );
        $shadow  = imagecolorallocatealpha( $im, 0, 0, 0, 70 );
        $acc     = imagecolorallocate( $im, $accent[0], $accent[1], $accent[2] );
        $pad     = (int) ( max( 0, min( 30, (int) $o['margin_x'] ) ) / 100 * $w );
        $padY    = (int) ( max( 0, min( 40, (int) $o['margin_y'] ) ) / 100 * $h );
        $maxW    = $w - 2 * $pad;
        $maxH    = (int) ( ( $h - 2 * $padY ) * ( 'middle' === $o['valign'] ? 0.9 : 0.75 ) );
        $lhf     = max( 0.8, min( 2, (int) $o['line_height'] / 100 ) );
        $size    = (int) ( (int) $o['font_size'] * $s );
        do {
            $lines = self::wrap( $title, $tfont, $size, $maxW );
            $lh    = (int) ( $size * $lhf );
            $total = $lh * ( count( $lines ) - 1 ) + $size;
            if ( $total <= $maxH || $size < 20 * $s ) break;
            $size = (int) ( $size * 0.92 );
        } while ( true );

        $xFor = function ( $tw, $bw = null ) use ( $o, $pad, $w ) {
            if ( 'center' === $o['align'] ) return (int) ( ( $w - $tw ) / 2 );
            if ( 'right' === $o['align'] )  return (int) ( $w - $pad - $tw );
            return $pad;
        };
        // Keep clear of the logo / site name when it sits on the same edge.
        $res = [ 'top' => 0, 'bottom' => 0 ];
        if ( ! empty( $o['logo_file'] ) || ( $site && ! empty( $o['show_site'] ) ) ) {
            $fh = ! empty( $o['logo_file'] ) ? (int) $o['logo_size'] * $s : (int) $o['site_size'] * $s;
            $e  = strtok( $o['logo_pos'] ?: 'bottom-left', '-' );
            $res[ $e ] = max( $res[ $e ], (int) ( 0.11 * $h + $fh ) );
        }
        if ( ! empty( $o['logo2_file'] ) ) {
            $e = strtok( $o['logo2_pos'] ?: 'bottom-right', '-' );
            $res[ $e ] = max( $res[ $e ], (int) ( 0.11 * $h + (int) $o['logo2_size'] * $s ) );
        }
        if ( 'top' === $o['valign'] ) {
            $y = max( $padY, $res['top'] ) + $size + ( empty( $o['accent_bar'] ) ? 0 : (int) ( 70 * $s ) );
        } elseif ( 'bottom' === $o['valign'] ) {
            $y = $h - max( $padY, $res['bottom'] ) - $total + $size;
        }
        else                                 $y = (int) ( ( $h - $total ) / 2 + $size );
        if ( ! empty( $o['accent_bar'] ) ) {
            $bw = (int) ( 300 * $s );
            $bx = $xFor( $bw );
            imagefilledrectangle( $im, $bx, $y - $size - (int) ( 70 * $s ), $bx + $bw, $y - $size - (int) ( 50 * $s ), $acc );
        }
        $off = max( 2, (int) ( 8 * $s ) );
        foreach ( $lines as $line ) {
            $bb = imagettfbbox( $size, 0, $tfont, $line );
            $x  = $xFor( abs( $bb[2] - $bb[0] ) );
            if ( ! empty( $o['shadow'] ) ) imagettftext( $im, $size, 0, $x + $off, $y + $off, $shadow, $tfont, $line );
            imagettftext( $im, $size, 0, $x, $y, $tcol, $tfont, $line );
            $y += $lh;
        }

        // 5) Logo (or site name text when no logo is set).
        $margin = (int) ( 0.07 * $h );
        $pos    = explode( '-', $o['logo_pos'] ?: 'bottom-left' );
        $logo   = ! empty( $o['logo_file'] ) ? self::load_logo( $o['logo_file'], (int) ( (int) $o['logo_size'] * $s ) ) : false;
        if ( $logo ) {
            $lh2 = max( 10, (int) ( (int) $o['logo_size'] * $s ) );
            $lw2 = (int) ( imagesx( $logo ) * $lh2 / imagesy( $logo ) );
            $lx  = 'right' === $pos[1] ? $w - $pad - $lw2 : ( 'center' === $pos[1] ? (int) ( ( $w - $lw2 ) / 2 ) : $pad );
            $ly  = 'top' === $pos[0] ? $margin : $h - $margin - $lh2;
            imagealphablending( $im, true );
            imagecopyresampled( $im, $logo, $lx, $ly, 0, 0, $lw2, $lh2, imagesx( $logo ), imagesy( $logo ) );
        } elseif ( $site && ! empty( $o['show_site'] ) ) {
            $fs  = (int) ( (int) $o['site_size'] * $s );
            $txt = self::apply_case( $site, 'upper' );
            $bb  = imagettfbbox( $fs, 0, $font, $txt );
            $tw  = abs( $bb[2] - $bb[0] );
            $lx  = 'right' === $pos[1] ? $w - $pad - $tw : ( 'center' === $pos[1] ? (int) ( ( $w - $tw ) / 2 ) : $pad );
            $ly  = 'top' === $pos[0] ? $margin + $fs : $h - $margin;
            imagettftext( $im, $fs, 0, $lx, $ly, $white, $font, $txt );
        }

        // 6) Second image (logo, QR code, badge...).
        $img2 = ! empty( $o['logo2_file'] ) ? self::load_logo( $o['logo2_file'], (int) ( (int) $o['logo2_size'] * $s ) ) : false;
        if ( $img2 ) {
            $p2  = explode( '-', $o['logo2_pos'] ?: 'bottom-right' );
            $ih  = max( 10, (int) ( (int) $o['logo2_size'] * $s ) );
            $iw  = (int) ( imagesx( $img2 ) * $ih / imagesy( $img2 ) );
            $ix  = 'left' === $p2[1] ? $pad : ( 'center' === $p2[1] ? (int) ( ( $w - $iw ) / 2 ) : $w - $pad - $iw );
            $iy  = 'top' === $p2[0] ? $margin : $h - $margin - $ih;
            if ( ! empty( $o['logo2_bg'] ) ) { // white card behind, e.g. for QR codes
                $bp = (int) ( $ih * 0.08 );
                imagefilledrectangle( $im, $ix - $bp, $iy - $bp, $ix + $iw + $bp, $iy + $ih + $bp, imagecolorallocate( $im, 255, 255, 255 ) );
            }
            imagealphablending( $im, true );
            imagecopyresampled( $im, $img2, $ix, $iy, 0, 0, $iw, $ih, imagesx( $img2 ), imagesy( $img2 ) );
        }

        $ok = imagejpeg( $im, $dest, $quality );
        if ( PHP_VERSION_ID < 80000 ) imagedestroy( $im );
        mt_srand();
        return $ok;
    }

    private static function wrap( $text, $font, $size, $maxW ) {
        $words = preg_split( '/\s+/u', $text );
        $lines = [];
        $cur   = '';
        foreach ( $words as $word ) {
            $try = '' === $cur ? $word : $cur . ' ' . $word;
            $box = imagettfbbox( $size, 0, $font, $try );
            if ( abs( $box[2] - $box[0] ) > $maxW && '' !== $cur ) {
                $lines[] = $cur;
                $cur = $word;
            } else {
                $cur = $try;
            }
        }
        if ( '' !== $cur ) $lines[] = $cur;
        return $lines;
    }

    private static function pts( array $a ) { return array_map( 'intval', $a ); }

    private static function rgb( $hex ) {
        return [ hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) ];
    }

    /** Finds a TTF font: plugin /fonts folder, cached download, then system fonts. */
    public static function font() {
        $wts = self::weights();
        if ( isset( $wts['Bold'] ) ) return $wts['Bold'];
        if ( $wts ) return reset( $wts );

        $up    = wp_upload_dir();
        $cache = trailingslashit( $up['basedir'] ) . 'lumos-post-cover/font.ttf';
        if ( file_exists( $cache ) && filesize( $cache ) > 10000 ) return $cache;

        $res = wp_remote_get( self::FONT_URL, [ 'timeout' => 30 ] );
        if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
            $body = wp_remote_retrieve_body( $res );
            if ( strlen( $body ) > 10000 ) {
                wp_mkdir_p( dirname( $cache ) );
                file_put_contents( $cache, $body );
                return $cache;
            }
        }
        foreach ( [
            '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/liberation/LiberationSans-Bold.ttf',
        ] as $f ) {
            if ( @file_exists( $f ) ) return $f;
        }
        return false;
    }

    /* ------------------------------------------------------- social tags */

    public static function og_url( $post_id = 0 ) {
        $post_id = $post_id ?: get_queried_object_id();
        $thumb   = (int) get_post_thumbnail_id( $post_id );
        if ( ! $thumb || $thumb !== (int) get_post_meta( $post_id, self::META_GEN, true ) ) return '';
        return (string) get_post_meta( $post_id, self::META_OG, true );
    }

    public static function filter_og( $img ) {
        if ( ! is_singular( 'post' ) ) return $img;
        return self::og_url() ?: $img;
    }

    /** Outputs OG tags only when no SEO plugin is handling them. */
    public static function og_tags() {
        if ( ! is_singular( 'post' ) ) return;
        if ( defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' ) || defined( 'AIOSEO_VERSION' )
            || defined( 'SEOPRESS_VERSION' ) || class_exists( 'Lumos_SEO_Front_End' ) || defined( 'LUMOS_SEO_VERSION' ) ) return;
        $url = self::og_url();
        if ( ! $url ) return;
        $id = get_queried_object_id();
        printf( "<meta property=\"og:type\" content=\"article\" />\n" );
        printf( "<meta property=\"og:title\" content=\"%s\" />\n", esc_attr( get_the_title( $id ) ) );
        printf( "<meta property=\"og:url\" content=\"%s\" />\n", esc_url( get_permalink( $id ) ) );
        printf( "<meta property=\"og:image\" content=\"%s\" />\n", esc_url( $url ) );
        printf( "<meta property=\"og:image:width\" content=\"1200\" />\n<meta property=\"og:image:height\" content=\"630\" />\n" );
        printf( "<meta name=\"twitter:card\" content=\"summary_large_image\" />\n" );
        printf( "<meta name=\"twitter:image\" content=\"%s\" />\n", esc_url( $url ) );
    }
}

Lumos_Post_Cover::init();

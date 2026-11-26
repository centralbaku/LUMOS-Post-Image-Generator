<?php
/** Settings page: Settings → Post Cover. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class Lumos_Post_Cover_Admin {

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ], 99 ); // after other Lumos plugins
        add_action( 'admin_init', [ __CLASS__, 'register' ] );
        add_action( 'wp_ajax_lpc_preview', [ __CLASS__, 'ajax_preview' ] );
        add_action( 'wp_ajax_lpc_svg_png', [ __CLASS__, 'ajax_svg_png' ] );
        add_action( 'delete_attachment', function ( $id ) {
            $f = get_attached_file( $id );
            if ( $f && file_exists( $f . '.lpc.png' ) ) @unlink( $f . '.lpc.png' );
        } );
        add_filter( 'plugin_action_links_' . plugin_basename( __DIR__ . '/lumos-post-cover.php' ), function ( $l ) {
            array_unshift( $l, '<a href="' . esc_url( admin_url( 'admin.php?page=lumos-post-cover' ) ) . '">Settings</a>' );
            return $l;
        } );
    }

    /**
     * Lives under the shared "LUMOS" top-level menu: joins an existing menu titled LUMOS
     * (whatever its slug), otherwise creates it.
     */
    public static function menu() {
        global $menu;
        $parent = '';
        $top    = '';
        foreach ( (array) $menu as $item ) {
            if ( isset( $item[0], $item[2] ) && 'LUMOS' === strtoupper( trim( wp_strip_all_tags( preg_replace( '#<span.*$#s', '', $item[0] ) ) ) ) ) {
                $parent = $item[2];
                break;
            }
        }
        if ( ! $parent ) {
            $parent = 'lumos';
            $top    = add_menu_page( 'LUMOS', 'LUMOS', 'manage_options', $parent, [ __CLASS__, 'page' ], 'dashicons-art', 58 );
        }
        $hook = add_submenu_page( $parent, 'Post Image Generator', 'Post Image Generator', 'manage_options', 'lumos-post-cover', [ __CLASS__, 'page' ] );
        if ( 'lumos' === $parent ) remove_submenu_page( 'lumos', 'lumos' ); // no duplicate "LUMOS" child
        add_action( 'admin_enqueue_scripts', function ( $h ) use ( $hook, $top ) {
            if ( $h === $hook || ( $top && $h === $top ) ) wp_enqueue_media();
        } );
    }

    public static function register() {
        register_setting( 'lpc', Lumos_Post_Cover::OPTION, [ 'sanitize_callback' => [ __CLASS__, 'sanitize' ] ] );
    }

    private static function pick( $v, array $allowed, $def ) { return in_array( $v, $allowed, true ) ? $v : $def; }
    private static function num( $v, $min, $max, $def ) { return null === $v || '' === $v ? $def : max( $min, min( $max, (int) $v ) ); }

    public static function sanitize( $in ) {
        $in = (array) $in;
        $d  = [ 'font_size' => 220, 'line_height' => 120, 'logo_size' => 180, 'site_size' => 70, 'overlay' => 45 ];
        return [
            'font_size'   => self::num( $in['font_size'] ?? null, 80, 400, 220 ),
            'font_weight' => self::pick( $in['font_weight'] ?? '', array_keys( Lumos_Post_Cover::weights() ), 'Bold' ),
            'text_case'   => self::pick( $in['text_case'] ?? '', [ 'none', 'upper', 'lower', 'title' ], 'none' ),
            'align'       => self::pick( $in['align'] ?? '', [ 'left', 'center', 'right' ], 'left' ),
            'valign'      => self::pick( $in['valign'] ?? '', [ 'top', 'middle', 'bottom' ], 'middle' ),
            'margin_x'    => self::num( $in['margin_x'] ?? null, 0, 30, 8 ),
            'margin_y'    => self::num( $in['margin_y'] ?? null, 0, 40, 12 ),
            'line_height' => self::num( $in['line_height'] ?? null, 80, 200, 120 ),
            'text_color'  => sanitize_hex_color( $in['text_color'] ?? '' ) ?: '#ffffff',
            'shadow'      => empty( $in['shadow'] ) ? 0 : 1,
            'accent_bar'  => empty( $in['accent_bar'] ) ? 0 : 1,
            'accent'      => sanitize_hex_color( $in['accent'] ?? '' ) ?: '',
            'logo_id'     => absint( $in['logo_id'] ?? 0 ),
            'logo_size'   => self::num( $in['logo_size'] ?? null, 40, 600, 180 ),
            'logo_pos'    => self::pick( $in['logo_pos'] ?? '', [ 'bottom-left', 'bottom-center', 'bottom-right', 'top-left', 'top-center', 'top-right' ], 'bottom-left' ),
            'logo2_id'    => absint( $in['logo2_id'] ?? 0 ),
            'logo2_size'  => self::num( $in['logo2_size'] ?? null, 40, 900, 300 ),
            'logo2_pos'   => self::pick( $in['logo2_pos'] ?? '', [ 'bottom-left', 'bottom-center', 'bottom-right', 'top-left', 'top-center', 'top-right' ], 'bottom-right' ),
            'logo2_bg'    => empty( $in['logo2_bg'] ) ? 0 : 1,
            'show_site'   => empty( $in['show_site'] ) ? 0 : 1,
            'site_size'   => self::num( $in['site_size'] ?? null, 30, 200, 70 ),
            'overlay'     => self::num( $in['overlay'] ?? null, 0, 90, 45 ),
            'bg_images'   => array_values( array_filter( array_map( 'intval', explode( ',', (string) ( $in['bg_images'] ?? '' ) ) ) ) ),
        ];
    }

    /** Renders a 1200x630 preview with unsaved values; returns a data URI. */
    public static function ajax_preview() {
        check_ajax_referer( 'lpc_preview' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'forbidden', 403 );
        $font = Lumos_Post_Cover::font();
        if ( ! $font ) wp_send_json_error( 'No font available' );

        $o    = self::sanitize( wp_unslash( $_POST['s'] ?? [] ) );
        $ids  = array_values( array_filter( $o['bg_images'], 'wp_attachment_is_image' ) );
        $pick = isset( $_POST['pick'] ) ? (int) $_POST['pick'] : -1;
        if ( $ids ) {
            $id = $pick >= 0 ? $ids[ $pick % count( $ids ) ] : $ids[ array_rand( $ids ) ];
            $o['bg_file'] = Lumos_Post_Cover::bg_path( $id );
        }
        $o['logo_file']  = $o['logo_id'] ? Lumos_Post_Cover::bg_path( $o['logo_id'] ) : '';
        $o['logo2_file'] = $o['logo2_id'] ? Lumos_Post_Cover::bg_path( $o['logo2_id'] ) : '';
        $title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ) ?: 'Sample post title for the cover image';
        $seed  = (int) ( $_POST['seed'] ?? 1 );
        $tmp   = wp_tempnam( 'lpc' ) . '.jpg';
        $site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        Lumos_Post_Cover::render( 1200, 630, $title, $site, $font, $seed, $tmp, 85, $o );
        $data = file_get_contents( $tmp );
        @unlink( $tmp );
        wp_send_json_success( 'data:image/jpeg;base64,' . base64_encode( $data ) );
    }

    /** Stores a browser-made PNG copy of an SVG logo next to the SVG (used when the server cannot render SVG). */
    public static function ajax_svg_png() {
        check_ajax_referer( 'lpc_preview' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'forbidden', 403 );
        $id   = absint( $_POST['id'] ?? 0 );
        $file = $id ? get_attached_file( $id ) : '';
        if ( ! $file || ! preg_match( '/\.svgz?$/i', $file ) ) wp_send_json_error( 'Not an SVG attachment' );
        $raw = (string) ( $_POST['png'] ?? '' );
        $raw = preg_replace( '#^data:image/png;base64,#', '', $raw );
        $bin = base64_decode( $raw, true );
        if ( ! $bin || strlen( $bin ) > 15 * MB_IN_BYTES || "\x89PNG" !== substr( $bin, 0, 4 ) ) wp_send_json_error( 'Bad PNG' );
        $gd = @imagecreatefromstring( $bin );
        if ( ! $gd ) wp_send_json_error( 'Bad PNG' );
        file_put_contents( $file . '.lpc.png', $bin );
        wp_send_json_success();
    }

    private static function select( $n, $k, $val, array $opts ) {
        echo '<select name="' . esc_attr( $n . '[' . $k . ']' ) . '" data-k="' . esc_attr( $k ) . '">';
        foreach ( $opts as $v => $label ) printf( '<option value="%s"%s>%s</option>', esc_attr( $v ), selected( $val, $v, false ), esc_html( $label ) );
        echo '</select>';
    }

    private static function range( $n, $k, $val, $min, $max, $step, $unit ) {
        printf( '<input type="range" min="%d" max="%d" step="%d" name="%s" value="%d" data-k="%s" data-unit="%s">',
            $min, $max, $step, esc_attr( $n . '[' . $k . ']' ), (int) $val, esc_attr( $k ), esc_attr( $unit ) );
    }

    public static function page() {
        $o    = Lumos_Post_Cover::settings();
        $n    = Lumos_Post_Cover::OPTION;
        $imgs = [];
        foreach ( $o['bg_images'] as $id ) {
            $u = wp_get_attachment_image_url( $id, 'thumbnail' );
            if ( $u ) $imgs[] = [ 'id' => $id, 'url' => $u ];
        }
        $logo_url  = $o['logo_id'] ? wp_get_attachment_image_url( $o['logo_id'], 'medium' ) : '';
        $logo2_url = $o['logo2_id'] ? wp_get_attachment_image_url( $o['logo2_id'], 'medium' ) : '';
        $positions = [ 'bottom-left' => 'Bottom left', 'bottom-center' => 'Bottom center', 'bottom-right' => 'Bottom right', 'top-left' => 'Top left', 'top-center' => 'Top center', 'top-right' => 'Top right' ];
        $weights  = array_keys( Lumos_Post_Cover::weights() );
        $wlabels  = [];
        foreach ( $weights as $w ) $wlabels[ $w ] = trim( preg_replace( '/([a-z])([A-Z])/', '$1 $2', $w ) );
        ?>
        <div class="wrap lpc">
            <h1>Post Image Generator</h1>
            <p>Cover images are generated automatically when a post with a title is saved and has no featured image.
               Each cover uses a random image from your background list (or a generated pattern if the list is empty).</p>
            <style>
                .lpc-grid{display:grid;grid-template-columns:minmax(340px,440px) 1fr;gap:28px;align-items:start}
                @media(max-width:1100px){.lpc-grid{grid-template-columns:1fr}}
                .lpc-side{position:sticky;top:46px}
                .lpc-card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:4px 20px 18px;margin-bottom:16px}
                .lpc-card h2{font-size:14px;margin:14px 0 14px;padding-bottom:8px;border-bottom:1px solid #f0f0f1}
                .lpc-row{margin:0 0 16px}.lpc-row>label:first-child{display:block;font-weight:600;margin-bottom:6px}
                .lpc-row input[type=range]{width:100%}.lpc-val{float:right;font-weight:400;color:#50575e}
                .lpc-two{display:grid;grid-template-columns:1fr 1fr;gap:12px}.lpc-two select{width:100%}
                .lpc-seg{display:inline-flex;border:1px solid #8c8f94;border-radius:4px;overflow:hidden}
                .lpc-seg label{padding:5px 12px;cursor:pointer;border-left:1px solid #8c8f94;margin:0}
                .lpc-seg label:first-child{border-left:0}.lpc-seg input{display:none}
                .lpc-seg input:checked+span{font-weight:600}.lpc-seg label:has(input:checked){background:#2271b1;color:#fff}
                .lpc-thumbs{display:flex;flex-wrap:wrap;gap:8px;margin:8px 0}
                .lpc-thumb{position:relative;width:84px;height:84px;border-radius:4px;overflow:hidden;cursor:pointer;outline:2px solid transparent}
                .lpc-thumb img{width:100%;height:100%;object-fit:cover;display:block}
                .lpc-thumb.on{outline-color:#2271b1}
                .lpc-thumb button{position:absolute;top:2px;right:2px;border:0;border-radius:50%;width:22px;height:22px;background:rgba(0,0,0,.65);color:#fff;cursor:pointer;line-height:20px}
                .lpc-logo{display:flex;align-items:center;gap:12px;margin-bottom:8px}
                .lpc-logo-box{width:160px;height:70px;border-radius:4px;background:#1d2327 repeating-conic-gradient(#2c3338 0 25%,#1d2327 0 50%) 0/16px 16px;display:flex;align-items:center;justify-content:center}
                .lpc-logo-box img{max-width:90%;max-height:80%}
                .lpc-logo-box span{color:#a7aaad;font-size:12px}
                #lpc-preview{width:100%;aspect-ratio:1200/630;background:#f0f0f1;border-radius:6px;display:block}
                .lpc-busy{opacity:.55;transition:opacity .2s}
            </style>
            <form method="post" action="options.php">
                <?php settings_fields( 'lpc' ); ?>
                <div class="lpc-grid">
                    <div>
                        <div class="lpc-card">
                            <h2>Title text</h2>
                            <div class="lpc-row">
                                <label>Font size <span class="lpc-val" data-for="font_size"></span></label>
                                <?php self::range( $n, 'font_size', $o['font_size'], 80, 400, 5, 'px' ); ?>
                                <p class="description">Maximum size; long titles shrink automatically to fit.</p>
                            </div>
                            <div class="lpc-row lpc-two">
                                <div><label><strong>Font weight</strong></label><br><?php self::select( $n, 'font_weight', $o['font_weight'], $wlabels ); ?></div>
                                <div><label><strong>Letter case</strong></label><br><?php self::select( $n, 'text_case', $o['text_case'], [ 'none' => 'As typed', 'upper' => 'UPPERCASE', 'lower' => 'lowercase', 'title' => 'Title Case' ] ); ?></div>
                            </div>
                            <div class="lpc-row lpc-two">
                                <div><label><strong>Horizontal</strong></label><br>
                                <span class="lpc-seg">
                                    <?php foreach ( [ 'left' => 'Left', 'center' => 'Center', 'right' => 'Right' ] as $v => $l ) : ?>
                                        <label><input type="radio" name="<?php echo $n; ?>[align]" value="<?php echo $v; ?>" data-k="align" <?php checked( $o['align'], $v ); ?>><span><?php echo $l; ?></span></label>
                                    <?php endforeach; ?>
                                </span></div>
                                <div><label><strong>Vertical</strong></label><br>
                                <span class="lpc-seg">
                                    <?php foreach ( [ 'top' => 'Top', 'middle' => 'Middle', 'bottom' => 'Bottom' ] as $v => $l ) : ?>
                                        <label><input type="radio" name="<?php echo $n; ?>[valign]" value="<?php echo $v; ?>" data-k="valign" <?php checked( $o['valign'], $v ); ?>><span><?php echo $l; ?></span></label>
                                    <?php endforeach; ?>
                                </span></div>
                            </div>
                            <div class="lpc-row">
                                <label>Side margin <span class="lpc-val" data-for="margin_x"></span></label>
                                <?php self::range( $n, 'margin_x', $o['margin_x'], 0, 30, 1, '%' ); ?>
                            </div>
                            <div class="lpc-row">
                                <label>Top / bottom margin <span class="lpc-val" data-for="margin_y"></span></label>
                                <?php self::range( $n, 'margin_y', $o['margin_y'], 0, 40, 1, '%' ); ?>
                                <p class="description">Used when the title is at the top or bottom.</p>
                            </div>
                            <div class="lpc-row">
                                <label>Line spacing <span class="lpc-val" data-for="line_height"></span></label>
                                <?php self::range( $n, 'line_height', $o['line_height'], 80, 200, 5, '%' ); ?>
                            </div>
                            <div class="lpc-row lpc-two">
                                <div><label><strong>Text colour</strong></label><br><input type="color" name="<?php echo $n; ?>[text_color]" value="<?php echo esc_attr( $o['text_color'] ); ?>" data-k="text_color"></div>
                                <div><label><strong>Effects</strong></label><br>
                                    <label><input type="checkbox" name="<?php echo $n; ?>[shadow]" value="1" data-k="shadow" <?php checked( $o['shadow'] ); ?>> Text shadow</label><br>
                                    <label><input type="checkbox" name="<?php echo $n; ?>[accent_bar]" value="1" data-k="accent_bar" <?php checked( $o['accent_bar'] ); ?>> Show accent line (above title)</label>
                                </div>
                            </div>
                            <div class="lpc-row">
                                <label>Accent line colour</label>
                                <input type="color" value="<?php echo esc_attr( $o['accent'] ?: '#f2c94c' ); ?>" id="lpc-accent-pick">
                                <label style="font-weight:400;display:inline"><input type="checkbox" id="lpc-accent-on" <?php checked( (bool) $o['accent'] ); ?>> Fixed colour (otherwise random)</label>
                                <input type="hidden" name="<?php echo $n; ?>[accent]" value="<?php echo esc_attr( $o['accent'] ); ?>" data-k="accent">
                            </div>
                        </div>

                        <div class="lpc-card">
                            <h2>Logo</h2>
                            <div class="lpc-row">
                                <div class="lpc-logo">
                                    <div class="lpc-logo-box" id="lpc-logo-box"><?php echo $logo_url ? '<img src="' . esc_url( $logo_url ) . '" alt="">' : '<span>No logo</span>'; ?></div>
                                    <div>
                                        <button type="button" class="button" id="lpc-logo-pick">Select logo</button>
                                        <button type="button" class="button-link-delete" id="lpc-logo-remove" <?php echo $o['logo_id'] ? '' : 'hidden'; ?>>Remove</button>
                                    </div>
                                </div>
                                <input type="hidden" name="<?php echo $n; ?>[logo_id]" value="<?php echo (int) $o['logo_id']; ?>" data-k="logo_id">
                                <p class="description">SVG or PNG with a transparent background (a white/light version works best on photos).</p>
                            </div>
                            <div class="lpc-row">
                                <label>Logo size <span class="lpc-val" data-for="logo_size"></span></label>
                                <?php self::range( $n, 'logo_size', $o['logo_size'], 40, 600, 10, 'px' ); ?>
                            </div>
                            <div class="lpc-row">
                                <label>Position</label>
                                <?php self::select( $n, 'logo_pos', $o['logo_pos'], $positions ); ?>
                            </div>
                            <div class="lpc-row">
                                <label style="font-weight:400"><input type="checkbox" name="<?php echo $n; ?>[show_site]" value="1" data-k="show_site" <?php checked( $o['show_site'] ); ?>> Show site name as text when no logo is selected</label>
                                <input type="hidden" name="<?php echo $n; ?>[site_size]" value="<?php echo (int) $o['site_size']; ?>">
                            </div>
                        </div>

                        <div class="lpc-card">
                            <h2>Second image (logo, QR code…)</h2>
                            <div class="lpc-row">
                                <div class="lpc-logo">
                                    <div class="lpc-logo-box" id="lpc-logo2-box"><?php echo $logo2_url ? '<img src="' . esc_url( $logo2_url ) . '" alt="">' : '<span>None</span>'; ?></div>
                                    <div>
                                        <button type="button" class="button" id="lpc-logo2-pick">Select image</button>
                                        <button type="button" class="button-link-delete" id="lpc-logo2-remove" <?php echo $o['logo2_id'] ? '' : 'hidden'; ?>>Remove</button>
                                    </div>
                                </div>
                                <input type="hidden" name="<?php echo $n; ?>[logo2_id]" value="<?php echo (int) $o['logo2_id']; ?>" data-k="logo2_id">
                                <p class="description">Optional. A partner logo, a QR code, a badge… SVG, PNG or JPG.</p>
                            </div>
                            <div class="lpc-row">
                                <label>Size <span class="lpc-val" data-for="logo2_size"></span></label>
                                <?php self::range( $n, 'logo2_size', $o['logo2_size'], 40, 900, 10, 'px' ); ?>
                            </div>
                            <div class="lpc-row lpc-two">
                                <div><label><strong>Position</strong></label><br><?php self::select( $n, 'logo2_pos', $o['logo2_pos'], $positions ); ?></div>
                                <div><label><strong>Backing</strong></label><br><label><input type="checkbox" name="<?php echo $n; ?>[logo2_bg]" value="1" data-k="logo2_bg" <?php checked( $o['logo2_bg'] ); ?>> White card behind (for QR codes)</label></div>
                            </div>
                        </div>

                        <div class="lpc-card">
                            <h2>Background</h2>
                            <div class="lpc-row">
                                <label>Background images</label>
                                <div class="lpc-thumbs" id="lpc-thumbs"></div>
                                <input type="hidden" name="<?php echo $n; ?>[bg_images]" value="<?php echo esc_attr( implode( ',', $o['bg_images'] ) ); ?>" data-k="bg_images">
                                <button type="button" class="button" id="lpc-add">Add images</button>
                                <p class="description">Large landscape photos (3840×2160 or bigger for sharp 4K). Click a thumbnail to preview it.</p>
                            </div>
                            <div class="lpc-row">
                                <label>Darkness <span class="lpc-val" data-for="overlay"></span></label>
                                <?php self::range( $n, 'overlay', $o['overlay'], 0, 90, 5, '%' ); ?>
                                <p class="description">Darkens photos so the title stays readable.</p>
                            </div>
                        </div>
                        <?php submit_button( 'Save settings' ); ?>
                    </div>

                    <div class="lpc-side">
                        <div class="lpc-card">
                            <h2>Live preview</h2>
                            <div class="lpc-row">
                                <label for="lpc-title">Preview title</label>
                                <input type="text" id="lpc-title" class="large-text" value="Alliance Multimodal plans to expand rail wagon fleet, logistics investments">
                            </div>
                            <img id="lpc-preview" alt="Cover preview">
                            <p><button type="button" class="button" id="lpc-shuffle">Shuffle background</button>
                               <span class="description">1200×630 social image; the 4K featured image looks the same.</span></p>
                        </div>
                    </div>
                </div>
            </form>
        </div>
        <script>
        (function($){
            var nonce = <?php echo wp_json_encode( wp_create_nonce( 'lpc_preview' ) ); ?>;
            var imgs  = <?php echo wp_json_encode( $imgs ); ?>;
            var pick = 0, seed = Math.floor(Math.random()*1e9), timer, req;
            var $ids = $('[data-k=bg_images]'), $acc = $('[data-k=accent]'), $logo = $('[data-k=logo_id]');

            function units(){ $('.lpc-val').each(function(){ var $i = $('[data-k='+$(this).data('for')+']'); $(this).text($i.val() + ' ' + $i.data('unit')); }); }
            function drawThumbs(){
                var $t = $('#lpc-thumbs').empty();
                imgs.forEach(function(im, i){
                    $('<div class="lpc-thumb'+(i===pick?' on':'')+'">').append($('<img>').attr('src', im.url))
                      .append($('<button type="button" title="Remove">×</button>').on('click', function(e){ e.stopPropagation(); imgs.splice(i,1); pick=0; sync(); }))
                      .on('click', function(){ pick=i; drawThumbs(); preview(); }).appendTo($t);
                });
            }
            function sync(){ $ids.val(imgs.map(function(x){return x.id;}).join(',')); drawThumbs(); preview(); }
            function settings(){
                var s = {};
                $('[data-k]').each(function(){
                    var k = $(this).data('k');
                    if (this.type === 'checkbox') s[k] = this.checked ? 1 : 0;
                    else if (this.type === 'radio') { if (this.checked) s[k] = this.value; }
                    else s[k] = $(this).val();
                });
                return s;
            }
            function preview(){
                clearTimeout(timer);
                timer = setTimeout(function(){
                    if (req) req.abort();
                    $('#lpc-preview').addClass('lpc-busy');
                    req = $.post(ajaxurl, { action:'lpc_preview', _ajax_nonce:nonce, s:settings(), title:$('#lpc-title').val(), seed:seed, pick:pick })
                      .done(function(r){ if (r.success) $('#lpc-preview').attr('src', r.data); })
                      .always(function(){ $('#lpc-preview').removeClass('lpc-busy'); });
                }, 250);
            }
            function accent(){ $acc.val($('#lpc-accent-on').is(':checked') ? $('#lpc-accent-pick').val() : ''); preview(); }
            // Rasterise an SVG to a 1200px-high transparent PNG and store it on the server as a fallback copy.
            function svgToPng(a){
                var d = $.Deferred();
                fetch(a.url, {credentials:'same-origin'}).then(function(r){ return r.text(); }).then(function(txt){
                    var doc = new DOMParser().parseFromString(txt, 'image/svg+xml'), svg = doc.documentElement;
                    var vb = (svg.getAttribute('viewBox') || '').split(/[\s,]+/).map(parseFloat);
                    var w = parseFloat(svg.getAttribute('width')) || vb[2] || 300, h = parseFloat(svg.getAttribute('height')) || vb[3] || 150;
                    if (!svg.getAttribute('viewBox')) svg.setAttribute('viewBox', '0 0 ' + w + ' ' + h);
                    var H = 1200, W = Math.round(H * w / h);
                    svg.setAttribute('width', W); svg.setAttribute('height', H);
                    var url = URL.createObjectURL(new Blob([new XMLSerializer().serializeToString(svg)], {type:'image/svg+xml'}));
                    var img = new Image();
                    img.onload = function(){
                        var c = document.createElement('canvas'); c.width = W; c.height = H;
                        c.getContext('2d').drawImage(img, 0, 0, W, H); URL.revokeObjectURL(url);
                        $.post(ajaxurl, { action:'lpc_svg_png', _ajax_nonce:nonce, id:a.id, png:c.toDataURL('image/png') }).always(d.resolve);
                    };
                    img.onerror = function(){ d.resolve(); };
                    img.src = url;
                }).catch(function(){ d.resolve(); });
                return d.promise();
            }
            function media(opts, cb){ var f = wp.media(opts); f.on('select', function(){ cb(f.state().get('selection')); }); f.open(); }

            $('input[type=range]').on('input', function(){ units(); preview(); });
            $('select[data-k], input[type=checkbox][data-k], input[type=radio][data-k], input[type=color][data-k]').on('change input', preview);
            $('#lpc-title').on('input', preview);
            $('#lpc-accent-pick').on('input', function(){ $('#lpc-accent-on').prop('checked', true); accent(); });
            $('#lpc-accent-on').on('change', accent);
            $('#lpc-shuffle').on('click', function(){ seed = Math.floor(Math.random()*1e9); if (imgs.length) pick = (pick+1) % imgs.length; drawThumbs(); preview(); });
            $('#lpc-add').on('click', function(){
                media({ title:'Background images', multiple:true, library:{type:'image'}, button:{text:'Use these images'} }, function(sel){
                    sel.each(function(a){
                        a = a.toJSON();
                        if (!imgs.some(function(x){return x.id===a.id;}))
                            imgs.push({ id:a.id, url:(a.sizes && a.sizes.thumbnail ? a.sizes.thumbnail.url : a.url) });
                    });
                    sync();
                });
            });
            function imagePicker(key, title, empty){
                var $in = $('[data-k='+key+']'), $box = $('#lpc-'+key.replace('_id','')+'-box'), $rm = $('#lpc-'+key.replace('_id','')+'-remove');
                $('#lpc-'+key.replace('_id','')+'-pick').on('click', function(){
                    media({ title:title, multiple:false, library:{type:['image/svg+xml','image/png','image/jpeg','image/webp','image/gif']}, button:{text:'Use this image'} }, function(sel){
                        var a = sel.first().toJSON();
                        $in.val(a.id);
                        $box.html($('<img alt="">').attr('src', a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url));
                        $rm.prop('hidden', false);
                        if (/svg/i.test(a.mime || a.subtype || a.url)) svgToPng(a).always(preview); else preview();
                    });
                });
                $rm.on('click', function(){ $in.val(0); $box.html('<span>'+empty+'</span>'); $(this).prop('hidden', true); preview(); });
            }
            imagePicker('logo_id', 'Select logo', 'No logo');
            imagePicker('logo2_id', 'Select second image', 'None');
            units(); drawThumbs(); preview();
        })(jQuery);
        </script>
        <?php
    }
}

Lumos_Post_Cover_Admin::init();

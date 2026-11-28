<?php
/**
 * Plugin Name: Peckal - Beleuchtungsrechner
 * Description: Stellt den Peckal - Beleuchtungsrechner unter /beleuchtungsrechner/ bereit, aktualisiert ihn automatisch aus GitHub und lädt LDT-Dateien zu Flos-Artikelnummern von professional.flos.com.
 * Version: 1.1.0
 * Author: Peckal Agency
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) exit;

class Peckal_Lichtrechner {
    const NS = 'peckal-lichtrechner/v1';
    const SITEMAP_INDEX = 'https://flospro.s3.eu-central-1.amazonaws.com/professional-sitemaps/sitemap.xml';
    const UA = 'PeckalBeleuchtungsrechner/1.1 (+https://www.peckal.at)';
    const REPO = 'Flos-Manfed/Peckal-Beleuchtungsrechner';
    const BRANCH = 'main';
    const APPFILE = 'beleuchtungsrechner.html';

    public static function init() {
        add_action('rest_api_init', [__CLASS__, 'routes']);
        add_action('init', [__CLASS__, 'rewrite']);
        add_filter('query_vars', function ($v) { $v[] = 'plr_app'; return $v; });
        add_action('template_redirect', [__CLASS__, 'serve_app']);
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('plr_weekly_index', [__CLASS__, 'build_index']);
        add_action('plr_hourly_sync', [__CLASS__, 'sync_github']);
        register_activation_hook(__FILE__, [__CLASS__, 'activate']);
        register_deactivation_hook(__FILE__, [__CLASS__, 'deactivate']);
    }

    /* ---------- Speicherorte ---------- */
    public static function dir() {
        $u = wp_upload_dir();
        $d = trailingslashit($u['basedir']) . 'peckal-lichtrechner';
        if (!is_dir($d)) {
            wp_mkdir_p($d . '/ldt');
            @file_put_contents($d . '/index.html', '');
            @file_put_contents($d . '/ldt/index.html', '');
        }
        return $d;
    }
    public static function app_file() { return self::dir() . '/beleuchtungsrechner.html'; }
    public static function index_file() { return self::dir() . '/flos-index.json'; }

    /* ---------- Aktivierung ---------- */
    public static function activate() {
        self::dir();
        self::rewrite();
        flush_rewrite_rules();
        if (!wp_next_scheduled('plr_weekly_index')) wp_schedule_event(time() + 300, 'weekly', 'plr_weekly_index');
        if (!wp_next_scheduled('plr_hourly_sync')) wp_schedule_event(time() + 60, 'hourly', 'plr_hourly_sync');
        self::sync_github();
    }
    public static function deactivate() {
        wp_clear_scheduled_hook('plr_weekly_index');
        wp_clear_scheduled_hook('plr_hourly_sync');
        flush_rewrite_rules();
    }

    /* ---------- App unter /lichtrechner/ ---------- */
    public static function rewrite() {
        add_rewrite_rule('^beleuchtungsrechner/?$', 'index.php?plr_app=1', 'top');
        if (get_option('plr_version') !== '1.1.0') {
            update_option('plr_version', '1.1.0');
            flush_rewrite_rules(false);
            if (!wp_next_scheduled('plr_hourly_sync')) wp_schedule_event(time() + 60, 'hourly', 'plr_hourly_sync');
        }
    }
    public static function serve_app() {
        if (!get_query_var('plr_app')) return;
        $f = self::app_file();
        if (!file_exists($f)) {
            status_header(404);
            echo 'Der Beleuchtungsrechner ist noch nicht installiert (WordPress → Werkzeuge → Beleuchtungsrechner).';
            exit;
        }
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        readfile($f);
        exit;
    }

    /* ---------- REST: LDT zu Artikelnummer ---------- */
    public static function routes() {
        register_rest_route(self::NS, '/ldt', [
            'methods' => 'GET',
            'permission_callback' => '__return_true',
            'callback' => [__CLASS__, 'rest_ldt'],
            'args' => ['code' => ['required' => true, 'type' => 'string']],
        ]);
    }

    public static function norm($code) {
        $c = strtolower(trim((string)$code));
        $c = preg_replace('/\s+/', '', $c);
        return $c;
    }

    private static function rate_ok() {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'x';
        $k = 'plr_rl_' . md5($ip);
        $n = (int)get_transient($k);
        if ($n >= 60) return false;
        set_transient($k, $n + 1, HOUR_IN_SECONDS);
        return true;
    }

    public static function rest_ldt(WP_REST_Request $req) {
        $code = self::norm($req->get_param('code'));
        if (!preg_match('/^\d{2}\.\d{4}\.[a-z0-9]{1,8}$/', $code)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Ungültiges Format. Beispiel: 03.9921.40A'], 400);
        }
        $cache = self::dir() . '/ldt/' . $code . '.json';
        if (file_exists($cache)) {
            $j = json_decode(file_get_contents($cache), true);
            if ($j) { $j['cached'] = true; return new WP_REST_Response($j, 200); }
        }
        if (!self::rate_ok()) return new WP_REST_Response(['ok' => false, 'error' => 'Zu viele Abfragen, bitte später erneut versuchen.'], 429);
        @set_time_limit(120);

        $url = self::find_product_url($code);
        if (!$url) return new WP_REST_Response(['ok' => false, 'error' => 'Artikelnummer auf professional.flos.com nicht gefunden.'], 404);

        $page = self::get($url);
        if (!$page) return new WP_REST_Response(['ok' => false, 'error' => 'Flos-Artikelseite nicht erreichbar.'], 502);
        $name = '';
        if (preg_match('/<title>([^<]+)<\/title>/i', $page, $m)) $name = trim(html_entity_decode(preg_replace('/\s*\|\s*Flos\s*$/i', '', $m[1]), ENT_QUOTES, 'UTF-8'));

        if (!preg_match_all('#https://flospro\.s3\.eu-central-1\.amazonaws\.com/product-assets/[A-Za-z0-9_\-/\.]+?\.zip#i', $page, $mm)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Auf der Artikelseite ist keine LDT-Datei hinterlegt.', 'product_url' => $url, 'name' => $name], 404);
        }
        $zips = array_values(array_unique($mm[0]));
        $ldt = null; $fname = '';
        foreach ($zips as $z) {
            $res = self::ldt_from_zip($z);
            if ($res) { list($ldt, $fname) = $res; break; }
        }
        if (!$ldt) return new WP_REST_Response(['ok' => false, 'error' => 'LDT-Datei konnte nicht gelesen werden.', 'product_url' => $url, 'name' => $name], 502);

        $out = ['ok' => true, 'code' => strtoupper($code), 'name' => $name, 'product_url' => $url, 'file' => $fname, 'ldt' => $ldt, 'fetched' => gmdate('c')];
        @file_put_contents($cache, wp_json_encode($out));
        return new WP_REST_Response($out, 200);
    }

    /* ---------- HTTP ---------- */
    private static function get($url, $timeout = 30) {
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!in_array($host, ['professional.flos.com', 'flospro.s3.eu-central-1.amazonaws.com', 'raw.githubusercontent.com'], true)) return null;
        $r = wp_remote_get($url, ['timeout' => $timeout, 'user-agent' => self::UA, 'redirection' => 3]);
        if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) return null;
        return wp_remote_retrieve_body($r);
    }

    private static function ldt_from_zip($zipUrl) {
        $body = self::get($zipUrl, 45);
        if (!$body) return null;
        if (!class_exists('ZipArchive')) return null;
        $tmp = tempnam(get_temp_dir(), 'plr');
        file_put_contents($tmp, $body);
        $za = new ZipArchive();
        $found = null;
        if ($za->open($tmp) === true) {
            for ($i = 0; $i < $za->numFiles; $i++) {
                $n = $za->getNameIndex($i);
                if (preg_match('/\.ldt$/i', $n)) {
                    $txt = $za->getFromIndex($i);
                    if ($txt !== false) {
                        if (!mb_check_encoding($txt, 'UTF-8')) $txt = mb_convert_encoding($txt, 'UTF-8', 'ISO-8859-1');
                        $found = [$txt, basename($n)];
                        break;
                    }
                }
            }
            $za->close();
        }
        @unlink($tmp);
        return $found;
    }

    /* ---------- Artikelindex aus der Flos-Sitemap ---------- */
    public static function load_index() {
        $f = self::index_file();
        if (!file_exists($f)) return null;
        $j = json_decode(file_get_contents($f), true);
        return is_array($j) ? $j : null;
    }

    public static function build_index() {
        @set_time_limit(300);
        $idx = self::get(self::SITEMAP_INDEX);
        if (!$idx) return false;
        preg_match_all('#<loc>\s*([^<]*sitemap_CatalogProduct-\d+\.xml)\s*</loc>#i', $idx, $m);
        $map = [];
        foreach ($m[1] as $sm) {
            $xml = self::get(trim($sm), 60);
            if (!$xml) continue;
            if (preg_match_all('#<loc>\s*https://professional\.flos\.com/en/global/product/([a-z0-9\-\.]*?-)?(\d{2}\.\d{4}\.[a-z0-9]{1,8})/\s*</loc>#i', $xml, $mm, PREG_SET_ORDER)) {
                foreach ($mm as $x) {
                    $code = strtolower($x[2]);
                    $map[$code] = '/en/global/product/' . strtolower($x[1]) . $code . '/';
                }
            }
            unset($xml);
        }
        if (count($map) < 100) return false;
        file_put_contents(self::index_file(), wp_json_encode(['built' => time(), 'count' => count($map), 'map' => $map]));
        return count($map);
    }

    public static function find_product_url($code) {
        $idx = self::load_index();
        if (!$idx || (!isset($idx['map'][$code]) && (time() - (int)$idx['built']) > DAY_IN_SECONDS)) {
            self::build_index();
            $idx = self::load_index();
        }
        if ($idx && isset($idx['map'][$code])) return 'https://professional.flos.com' . $idx['map'][$code];
        return null;
    }

    /* ---------- Automatische Aktualisierung aus GitHub ---------- */
    public static function sync_github() {
        $url = 'https://raw.githubusercontent.com/' . self::REPO . '/' . self::BRANCH . '/' . self::APPFILE . '?t=' . time();
        $html = self::get($url, 30);
        $st = ['checked' => time(), 'ok' => false, 'msg' => ''];
        if (!$html) { $st['msg'] = 'GitHub nicht erreichbar oder Datei fehlt.'; update_option('plr_sync', $st, false); return false; }
        if (stripos($html, 'Beleuchtungsrechner') === false || stripos($html, '</html>') === false) {
            $st['msg'] = 'Datei auf GitHub ist unvollständig – nicht übernommen.'; update_option('plr_sync', $st, false); return false;
        }
        $hash = sha1($html);
        $f = self::app_file();
        $old = file_exists($f) ? sha1_file($f) : '';
        $st['ok'] = true; $st['hash'] = substr($hash, 0, 10);
        if ($hash !== $old) {
            if ($old) @copy($f, self::dir() . '/beleuchtungsrechner-vorher.html');
            file_put_contents($f, $html);
            $st['updated'] = time();
            $st['msg'] = 'Neue Version übernommen.';
        } else {
            $prev = get_option('plr_sync', []);
            if (!empty($prev['updated'])) $st['updated'] = $prev['updated'];
            $st['msg'] = 'Bereits aktuell.';
        }
        update_option('plr_sync', $st, false);
        return $hash !== $old;
    }

    /* ---------- Admin-Seite ---------- */
    public static function menu() {
        add_management_page('Beleuchtungsrechner', 'Beleuchtungsrechner', 'manage_options', 'peckal-lichtrechner', [__CLASS__, 'admin_page']);
    }

    public static function admin_page() {
        if (!current_user_can('manage_options')) return;
        $msg = '';
        if (!empty($_POST['plr_action']) && check_admin_referer('plr_admin')) {
            if ($_POST['plr_action'] === 'sync') {
                $ch = self::sync_github(); $s = get_option('plr_sync', []);
                $msg = 'GitHub: ' . ($s['msg'] ?? '');
            } elseif ($_POST['plr_action'] === 'upload' && !empty($_FILES['plr_file']['tmp_name'])) {
                $n = $_FILES['plr_file']['name'];
                $c = file_get_contents($_FILES['plr_file']['tmp_name']);
                if (preg_match('/\.html?$/i', $n) && stripos($c, 'Beleuchtungsrechner') !== false) {
                    if (file_exists(self::app_file())) @copy(self::app_file(), self::dir() . '/beleuchtungsrechner-vorher.html');
                    file_put_contents(self::app_file(), $c);
                    $msg = 'Beleuchtungsrechner manuell aktualisiert.';
                } else {
                    $msg = 'Bitte die Datei „beleuchtungsrechner.html“ wählen.';
                }
            } elseif ($_POST['plr_action'] === 'index') {
                $n = self::build_index();
                $msg = $n ? "Artikelindex aufgebaut: $n Flos-Artikel." : 'Artikelindex konnte nicht geladen werden.';
            }
        }
        $idx = self::load_index();
        $app = file_exists(self::app_file());
        $ldtCount = count(glob(self::dir() . '/ldt/*.json') ?: []);
        $s = get_option('plr_sync', []);
        echo '<div class="wrap"><h1>Peckal - Beleuchtungsrechner</h1>';
        if ($msg) echo '<div class="notice notice-info"><p>' . esc_html($msg) . '</p></div>';
        echo '<p><b>GitHub-Abgleich:</b> ' . esc_html(self::REPO) . ' · ' . (empty($s['checked']) ? 'noch nicht geprüft' : esc_html('zuletzt geprüft ' . date_i18n('d.m.Y H:i', $s['checked']) . ' – ' . ($s['msg'] ?? '') . (empty($s['updated']) ? '' : ' (letzte neue Version ' . date_i18n('d.m.Y H:i', $s['updated']) . ')'))) . '</p>';
        echo '<p><b>Adresse:</b> <a href="' . esc_url(home_url('/beleuchtungsrechner/')) . '" target="_blank">' . esc_html(home_url('/beleuchtungsrechner/')) . '</a> ' . ($app ? '✔ installiert, Stand ' . esc_html(date_i18n('d.m.Y H:i', filemtime(self::app_file()))) : '– noch nicht hochgeladen') . '</p>';
        echo '<p><b>Flos-Artikelindex:</b> ' . ($idx ? esc_html($idx['count'] . ' Artikel, Stand ' . date_i18n('d.m.Y H:i', $idx['built'])) : 'noch nicht aufgebaut (passiert automatisch bei der ersten Abfrage)') . '</p>';
        echo '<p><b>Gespeicherte LDT-Dateien:</b> ' . (int)$ldtCount . '</p>';
        echo '<form method="post" enctype="multipart/form-data">';
        wp_nonce_field('plr_admin');
        echo '<h2>Aktualisierung</h2><p>Neue Versionen werden stündlich automatisch von GitHub übernommen. <button class="button button-primary" name="plr_action" value="sync">Jetzt von GitHub aktualisieren</button></p>';
        echo '<p>Notfalls manuell: <input type="file" name="plr_file" accept=".html"> <button class="button" name="plr_action" value="upload">Hochladen</button></p>';
        echo '<h2>Artikelindex</h2><p><button class="button" name="plr_action" value="index">Jetzt neu aufbauen</button> (läuft sonst wöchentlich automatisch)</p>';
        echo '</form></div>';
    }
}

Peckal_Lichtrechner::init();

<?php
/**
 * Plugin Name: Aplikasi Auto Posting By Kaka Malik
 * Description: Sistem penerbitan artikel otonom dengan jadwal acak 24 jam, optimasi penuh Yoast SEO, serta Featured Image otomatis (WebP <100KB).
 * Version: 1.9
 * Author: Kaka Malik
 * License: GPL v2 or later
 */

if (!defined('ABSPATH')) {
    exit; // Mencegah akses langsung ke file
}

// Konfigurasi GitHub Auto-Update
define('GAP_GITHUB_USER', 'maulanaisme');
define('GAP_GITHUB_REPO', 'MalikAutoPost');
define('GAP_PLUGIN_SLUG', plugin_basename(__FILE__));
define('GAP_PLUGIN_VERSION', '1.9'); // Samakan dengan header Version di atas

// Hentikan jadwal cron otomatis saat plugin dinonaktifkan
register_deactivation_hook(__FILE__, function() {
    wp_clear_scheduled_hook('gap_autonomous_random_cron');
});

// 1. Daftarkan Menu Pengaturan di Dashboard WordPress
add_action('admin_menu', function() {
    add_menu_page(
        'Kaka Malik Post',
        'Kaka Bos Malik',
        'manage_options',
        'gemini-auto-post',
        'gap_render_admin_dashboard',
        'dashicons-superhero-alt',
        30
    );
});

// Helper: Ambil Data Rilis Terbaru dari GitHub (bisa paksa bypass cache)
function gap_fetch_github_release($force_refresh = false) {
    $cache_key = 'gap_github_release_cache';

    if ($force_refresh) {
        delete_transient($cache_key);
    } else {
        $cached = get_transient($cache_key);
        if (false !== $cached) {
            return $cached;
        }
    }

    $url = 'https://api.github.com/repos/' . GAP_GITHUB_USER . '/' . GAP_GITHUB_REPO . '/releases/latest';
    $response = wp_remote_get($url, [
        'headers' => [
            'Accept'     => 'application/vnd.github.v3+json',
            'User-Agent' => 'WordPress/' . get_bloginfo('version') . '; ' . home_url('/'),
        ],
        'timeout' => 15,
    ]);

    if (is_wp_error($response)) {
        return ['error' => $response->get_error_message()];
    }

    $code = wp_remote_retrieve_response_code($response);
    if ($code !== 200) {
        return ['error' => 'GitHub API merespons HTTP ' . $code . '. Pastikan repository bersifat Public dan sudah memiliki Release.'];
    }

    $release = json_decode(wp_remote_retrieve_body($response), true);
    if (empty($release['tag_name'])) {
        return ['error' => 'Data tag versi tidak ditemukan di rilis terbaru GitHub.'];
    }

    set_transient($cache_key, $release, 6 * HOUR_IN_SECONDS);
    return $release;
}

// Helper: Ambil Data Laporan Artikel Auto-Post (Mingguan, Bulanan, Tahunan)
function gap_get_generated_reports($period = 'weekly') {
    $now_wita = new DateTime('now', new DateTimeZone('Asia/Makassar'));
    $start    = clone $now_wita;

    if ($period === 'monthly') {
        $start->modify('-30 days');
    } elseif ($period === 'yearly') {
        $start->modify('-365 days');
    } else {
        $start->modify('-7 days');
    }

    return get_posts([
        'post_type'      => 'post',
        'post_status'    => ['publish', 'draft', 'future'],
        'posts_per_page' => 200,
        'meta_key'       => '_gap_generated',
        'meta_value'     => '1',
        'date_query'     => [
            [
                'after'     => $start->format('Y-m-d 00:00:00'),
                'inclusive' => true,
            ],
        ],
        'orderby'        => 'date',
        'order'          => 'DESC',
    ]);
}

// Helper: Tes Koneksi Langsung Semua API (Tombol Cek Sistem)
function gap_run_system_api_check() {
    $results  = [];
    $img_mode = get_option('gap_image_provider', 'api_only_random');

    // 1. Cek Google AI Studio (Gemini)
    $gemini_key = trim(get_option('gap_api_key', ''));
    if (empty($gemini_key)) {
        $results['Gemini AI'] = ['status' => 'skip', 'detail' => 'API Key belum diisi.'];
    } else {
        $model_name = 'gemini-3.5-flash-lite';
        $endpoint   = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model_name . ':generateContent?key=' . rawurlencode($gemini_key);
        $response   = wp_remote_post($endpoint, [
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode([
                'contents'         => [['parts' => [['text' => 'Reply with OK']]]],
                'generationConfig' => ['maxOutputTokens' => 5],
            ]),
            'timeout' => 20,
        ]);
        if (is_wp_error($response)) {
            $results['Gemini AI'] = ['status' => 'error', 'detail' => $response->get_error_message()];
        } else {
            $code = wp_remote_retrieve_response_code($response);
            $body = json_decode(wp_remote_retrieve_body($response), true);
            if ($code === 200) {
                $results['Gemini AI'] = ['status' => 'ok', 'detail' => "Normal (HTTP 200) - Model {$model_name} aktif."];
            } else {
                $err_msg = $body['error']['message'] ?? ('HTTP ' . $code);
                $results['Gemini AI'] = ['status' => 'error', 'detail' => $err_msg];
            }
        }
    }

    // 2. Cek API Penyedia Gambar (Otomatis dilewati jika mode diset ke Web Sendiri / local)
    if ($img_mode === 'local') {
        $results['API Gambar (Pixabay / Pexels / Unsplash)'] = [
            'status' => 'skip',
            'detail' => 'Dinonaktifkan - Sumber foto sedang diset ke Hanya Web Sendiri (Media Library Lokal).',
        ];
    } else {
        // Cek Pixabay API
        $pixabay_key = trim(get_option('gap_pixabay_api_key', ''));
        if (empty($pixabay_key)) {
            $results['Pixabay API'] = ['status' => 'skip', 'detail' => 'API Key belum diisi.'];
        } else {
            $url = add_query_arg([
                'key'        => $pixabay_key,
                'q'          => 'ocean',
                'image_type' => 'photo',
                'per_page'   => 3,
            ], 'https://pixabay.com/api/');
            $response = wp_remote_get($url, ['timeout' => 15]);
            if (is_wp_error($response)) {
                $results['Pixabay API'] = ['status' => 'error', 'detail' => $response->get_error_message()];
            } else {
                $code = wp_remote_retrieve_response_code($response);
                $body = json_decode(wp_remote_retrieve_body($response), true);
                if ($code === 200 && isset($body['totalHits'])) {
                    $results['Pixabay API'] = ['status' => 'ok', 'detail' => "Normal (HTTP 200) - {$body['totalHits']} foto tersedia."];
                } else {
                    $results['Pixabay API'] = ['status' => 'error', 'detail' => "Gagal (HTTP {$code}). Periksa API Key Pixabay."];
                }
            }
        }

        // Cek Pexels API
        $pexels_key = trim(get_option('gap_pexels_api_key', ''));
        if (empty($pexels_key)) {
            $results['Pexels API'] = ['status' => 'skip', 'detail' => 'API Key belum diisi.'];
        } else {
            $url = add_query_arg(['query' => 'ocean', 'per_page' => 1], 'https://api.pexels.com/v1/search');
            $response = wp_remote_get($url, [
                'headers' => ['Authorization' => $pexels_key],
                'timeout' => 15,
            ]);
            if (is_wp_error($response)) {
                $results['Pexels API'] = ['status' => 'error', 'detail' => $response->get_error_message()];
            } else {
                $code = wp_remote_retrieve_response_code($response);
                $body = json_decode(wp_remote_retrieve_body($response), true);
                if ($code === 200 && isset($body['total_results'])) {
                    $results['Pexels API'] = ['status' => 'ok', 'detail' => "Normal (HTTP 200) - {$body['total_results']} foto tersedia."];
                } else {
                    $results['Pexels API'] = ['status' => 'error', 'detail' => "Gagal (HTTP {$code}). Periksa API Key Pexels."];
                }
            }
        }

        // Cek Unsplash API
        $unsplash_key = trim(get_option('gap_unsplash_api_key', ''));
        if (empty($unsplash_key)) {
            $results['Unsplash API'] = ['status' => 'skip', 'detail' => 'Access Key belum diisi.'];
        } else {
            $url = add_query_arg(['query' => 'ocean', 'per_page' => 1], 'https://api.unsplash.com/search/photos');
            $response = wp_remote_get($url, [
                'headers' => ['Authorization' => 'Client-ID ' . $unsplash_key],
                'timeout' => 15,
            ]);
            if (is_wp_error($response)) {
                $results['Unsplash API'] = ['status' => 'error', 'detail' => $response->get_error_message()];
            } else {
                $code = wp_remote_retrieve_response_code($response);
                $body = json_decode(wp_remote_retrieve_body($response), true);
                if ($code === 200 && isset($body['total'])) {
                    $results['Unsplash API'] = ['status' => 'ok', 'detail' => "Normal (HTTP 200) - {$body['total']} foto tersedia."];
                } else {
                    $err = is_array($body['errors'] ?? null) ? implode(', ', $body['errors']) : "HTTP {$code}";
                    $results['Unsplash API'] = ['status' => 'error', 'detail' => "Gagal ({$err}). Periksa Access Key Unsplash."];
                }
            }
        }
    }

    // 3. Cek Dukungan WebP di Server Hosting
    $webp_supported = wp_image_editor_supports(['mime_type' => 'image/webp']);
    $results['Konversi WebP Server'] = $webp_supported
        ? ['status' => 'ok', 'detail' => 'Aktif - GD/Imagick mendukung WebP.']
        : ['status' => 'error', 'detail' => 'WebP belum aktif di PHP server hosting Anda.'];

    return $results;
}

// 2. Render Halaman Pengaturan & Pemrosesan Form Aman
function gap_render_admin_dashboard() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Anda tidak memiliki izin untuk mengakses halaman ini.'));
    }

    $system_check_results = null;

    // Proses Tombol Cek Update Manual dari GitHub
    if (isset($_POST['gap_check_update_now']) && check_admin_referer('gap_check_update_nonce')) {
        $release = gap_fetch_github_release(true);
        // Paksa WordPress mengecek ulang daftar update plugin
        delete_site_transient('update_plugins');
        wp_update_plugins();

        if (!empty($release['error'])) {
            echo '<div class="notice notice-error is-dismissible"><p><strong>Gagal cek update:</strong> ' . esc_html($release['error']) . '</p></div>';
        } else {
            $remote_version = ltrim($release['tag_name'], 'vV');
            if (version_compare(GAP_PLUGIN_VERSION, $remote_version, '<')) {
                $plugins_url = admin_url('update-core.php');
                echo '<div class="notice notice-warning is-dismissible"><p><strong>Update tersedia!</strong> Versi terbaru di GitHub adalah <strong>v' . esc_html($remote_version) . '</strong> (versi terpasang: v' . esc_html(GAP_PLUGIN_VERSION) . '). Cache sudah dihapus — silakan buka <a href="' . esc_url($plugins_url) . '"><strong>Dashboard → Updates</strong></a> untuk langsung update.</p></div>';
            } else {
                echo '<div class="notice notice-success is-dismissible"><p><strong>Sudah paling baru!</strong> Plugin Anda (v' . esc_html(GAP_PLUGIN_VERSION) . ') sama atau lebih baru dari rilis GitHub (v' . esc_html($remote_version) . ').</p></div>';
            }
        }
    }

    // Proses Tombol Cek Sistem
    if (isset($_POST['gap_run_system_check']) && check_admin_referer('gap_system_check_nonce')) {
        $system_check_results = gap_run_system_api_check();
    }

    // Proses Tombol Cepat Aktifkan / Nonaktifkan (Stop)
    if (isset($_POST['gap_toggle_status']) && check_admin_referer('gap_toggle_status_nonce')) {
        $current_enabled = get_option('gap_enabled', '0');
        $new_enabled     = ($current_enabled === '1') ? '0' : '1';
        update_option('gap_enabled', $new_enabled, false);

        wp_clear_scheduled_hook('gap_autonomous_random_cron');
        if ($new_enabled === '1') {
            gap_schedule_next_random_slot();
            echo '<div class="notice notice-success is-dismissible"><p><strong>Auto-Posting DIAKTIFKAN!</strong> Jadwal hitung mundur baru telah dimulai.</p></div>';
        } else {
            echo '<div class="notice notice-warning is-dismissible"><p><strong>Auto-Posting DINONAKTIFKAN (STOP).</strong> Semua jadwal otomatis telah dihentikan.</p></div>';
        }
    }

    // Proses Simpan Pengaturan
    if (isset($_POST['gap_save_settings']) && check_admin_referer('gap_save_settings_nonce')) {
        update_option('gap_enabled', isset($_POST['gap_enabled']) ? '1' : '0', false);

        // Simpan Gemini API Key
        $raw_api_key = isset($_POST['gap_api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['gap_api_key']))) : '';
        if (!empty($raw_api_key) && strpos($raw_api_key, '••••••••') === false) {
            update_option('gap_api_key', $raw_api_key, false);
        }
        if (isset($_POST['gap_clear_api_key'])) {
            delete_option('gap_api_key');
        }

        // Simpan Pixabay API Key
        $raw_pixabay_key = isset($_POST['gap_pixabay_api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['gap_pixabay_api_key']))) : '';
        if (!empty($raw_pixabay_key) && strpos($raw_pixabay_key, '••••••••') === false) {
            update_option('gap_pixabay_api_key', $raw_pixabay_key, false);
        }
        if (isset($_POST['gap_clear_pixabay_key'])) {
            delete_option('gap_pixabay_api_key');
        }

        // Simpan Pexels API Key
        $raw_pexels_key = isset($_POST['gap_pexels_api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['gap_pexels_api_key']))) : '';
        if (!empty($raw_pexels_key) && strpos($raw_pexels_key, '••••••••') === false) {
            update_option('gap_pexels_api_key', $raw_pexels_key, false);
        }
        if (isset($_POST['gap_clear_pexels_key'])) {
            delete_option('gap_pexels_api_key');
        }

        // Simpan Unsplash Access Key
        $raw_unsplash_key = isset($_POST['gap_unsplash_api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['gap_unsplash_api_key']))) : '';
        if (!empty($raw_unsplash_key) && strpos($raw_unsplash_key, '••••••••') === false) {
            update_option('gap_unsplash_api_key', $raw_unsplash_key, false);
        }
        if (isset($_POST['gap_clear_unsplash_key'])) {
            delete_option('gap_unsplash_api_key');
        }

        $allowed_providers = ['api_only_random', 'random', 'auto', 'pixabay', 'pexels', 'unsplash', 'local'];
        $image_provider    = isset($_POST['gap_image_provider']) && in_array($_POST['gap_image_provider'], $allowed_providers, true) ? $_POST['gap_image_provider'] : 'api_only_random';
        update_option('gap_image_provider', $image_provider, false);

        $articles_per_day = isset($_POST['gap_articles_per_day']) ? max(1, min(24, absint($_POST['gap_articles_per_day']))) : 8;
        $skill_prompt     = isset($_POST['gap_skill_prompt']) ? wp_kses_post(wp_unslash($_POST['gap_skill_prompt'])) : '';
        $post_status      = isset($_POST['gap_post_status']) && in_array($_POST['gap_post_status'], ['publish', 'draft'], true) ? $_POST['gap_post_status'] : 'draft';
        $category_id      = isset($_POST['gap_post_category']) ? absint($_POST['gap_post_category']) : 1;
        $author_id        = isset($_POST['gap_post_author']) ? absint($_POST['gap_post_author']) : get_current_user_id();
        $media_keyword    = isset($_POST['gap_media_keyword']) ? sanitize_text_field(wp_unslash($_POST['gap_media_keyword'])) : '';

        update_option('gap_articles_per_day', $articles_per_day, false);
        update_option('gap_skill_prompt', $skill_prompt, false);
        update_option('gap_post_status', $post_status, false);
        update_option('gap_post_category', $category_id, false);
        update_option('gap_post_author', $author_id, false);
        update_option('gap_media_keyword', $media_keyword, false);

        wp_clear_scheduled_hook('gap_autonomous_random_cron');
        if (isset($_POST['gap_enabled'])) {
            gap_schedule_next_random_slot();
        }

        echo '<div class="notice notice-success is-dismissible"><p><strong>Pengaturan berhasil disimpan dan jadwal acak (' . esc_html($articles_per_day) . ' artikel/hari) diperbarui!</strong></p></div>';
    }

    // Proses Uji Coba Manual 1 Artikel
    if (isset($_POST['gap_run_manual_test']) && check_admin_referer('gap_manual_test_nonce')) {
        $test_result = gap_run_autonomous_article_generator(true);
        $notice_type = (strpos($test_result, 'Berhasil') !== false) ? 'notice-success' : 'notice-error';
        echo '<div class="notice ' . esc_attr($notice_type) . ' is-dismissible"><p><strong>Hasil Uji Coba:</strong> ' . esc_html($test_result) . '</p></div>';
    }

    // Ambil nilai tersimpan
    $enabled             = get_option('gap_enabled', '0');
    $is_active           = ($enabled === '1');
    $articles_per_day    = max(1, min(24, absint(get_option('gap_articles_per_day', 8))));
    $saved_api_key       = trim(get_option('gap_api_key', ''));
    $masked_key          = !empty($saved_api_key) ? '••••••••••••••••••••••••' . substr($saved_api_key, -4) : '';

    $saved_pixabay_key   = trim(get_option('gap_pixabay_api_key', ''));
    $masked_pixabay_key  = !empty($saved_pixabay_key) ? '••••••••••••••••••••••••' . substr($saved_pixabay_key, -4) : '';

    $saved_pexels_key    = trim(get_option('gap_pexels_api_key', ''));
    $masked_pexels_key   = !empty($saved_pexels_key) ? '••••••••••••••••••••••••' . substr($saved_pexels_key, -4) : '';

    $saved_unsplash_key  = trim(get_option('gap_unsplash_api_key', ''));
    $masked_unsplash_key = !empty($saved_unsplash_key) ? '••••••••••••••••••••••••' . substr($saved_unsplash_key, -4) : '';

    $image_provider      = get_option('gap_image_provider', 'api_only_random');
    $skill_prompt        = get_option('gap_skill_prompt', '');
    $post_status         = get_option('gap_post_status', 'draft');
    $category_id         = get_option('gap_post_category', 1);
    $author_id           = get_option('gap_post_author', get_current_user_id());
    $media_keyword       = get_option('gap_media_keyword', '');
    $last_log            = get_option('gap_last_log', 'Belum ada aktivitas generasi artikel.');
    $next_cron           = wp_next_scheduled('gap_autonomous_random_cron');
    $wita_tz             = new DateTimeZone('Asia/Makassar');
    $next_run_str        = ($is_active && $next_cron) ? wp_date('d M Y, H:i:s', $next_cron, $wita_tz) . ' WITA' : 'Berhenti / Nonaktif';
    $border_color        = $is_active ? '#16a34a' : '#dc2626';

    // Data Laporan
    $report_tab     = isset($_GET['gap_report']) && in_array($_GET['gap_report'], ['weekly', 'monthly', 'yearly'], true) ? $_GET['gap_report'] : 'weekly';
    $weekly_posts   = gap_get_generated_reports('weekly');
    $monthly_posts  = gap_get_generated_reports('monthly');
    $yearly_posts   = gap_get_generated_reports('yearly');
    $active_reports = ($report_tab === 'monthly') ? $monthly_posts : (($report_tab === 'yearly') ? $yearly_posts : $weekly_posts);
    $base_page_url  = admin_url('admin.php?page=gemini-auto-post');
    ?>
    <style>
        .gap-wrap { max-width: 1120px; margin: 20px 20px 0 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #1e293b; }
        .gap-header { margin-bottom: 20px; }
        .gap-header h1 { font-size: 24px; font-weight: 700; color: #0f172a; margin: 0 0 6px; padding: 0; }
        .gap-header p { margin: 0; color: #64748b; font-size: 13.5px; }
        .gap-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px 24px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04); }
        .gap-status-card { border-left: 5px solid <?php echo esc_attr($border_color); ?>; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px; }
        .gap-badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; letter-spacing: 0.4px; }
        .gap-badge-on { background: #dcfce7; color: #166534; }
        .gap-badge-off { background: #fee2e2; color: #991b1b; }
        .gap-badge-skip { background: #f1f5f9; color: #475569; }
        .gap-countdown { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 17px; font-weight: 700; color: #1d4ed8; background: #eff6ff; border: 1px solid #bfdbfe; padding: 3px 12px; border-radius: 6px; margin-left: 6px; }
        .gap-btn-toggle { border: none; border-radius: 8px; padding: 10px 20px; font-size: 14px; font-weight: 600; cursor: pointer; color: #fff; transition: opacity 0.15s ease; }
        .gap-btn-toggle:hover { opacity: 0.9; }
        .gap-stats-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-bottom: 18px; }
        .gap-stat-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px 18px; }
        .gap-stat-box .label { font-size: 12px; color: #64748b; text-transform: uppercase; font-weight: 600; letter-spacing: 0.4px; }
        .gap-stat-box .value { font-size: 28px; font-weight: 700; color: #0f172a; margin-top: 4px; }
        .gap-tabs { display: flex; gap: 8px; margin-bottom: 14px; border-bottom: 1px solid #e2e8f0; padding-bottom: 10px; }
        .gap-tab { text-decoration: none; padding: 7px 14px; border-radius: 7px; font-size: 13px; font-weight: 600; color: #475569; background: #f1f5f9; }
        .gap-tab.active, .gap-tab:hover { background: #0f172a; color: #fff; }
        .gap-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .gap-table th { text-align: left; padding: 10px 12px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; color: #475569; font-weight: 600; }
        .gap-table td { padding: 10px 12px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
        .gap-table tr:last-child td { border-bottom: none; }
        .gap-section-title { font-size: 16px; font-weight: 700; color: #0f172a; margin: 0 0 14px; }
        .gap-footer { text-align: center; padding: 18px 0 10px; font-size: 12.5px; color: #64748b; }
        @media (max-width: 782px) { .gap-stats-grid { grid-template-columns: 1fr; } }
    </style>

    <div class="wrap gap-wrap">
        <div class="gap-header">
            <h1>Aplikasi Auto Posting By Kaka Malik <span style="font-size:13px; font-weight:600; color:#64748b;">v<?php echo esc_html(GAP_PLUGIN_VERSION); ?></span></h1>
            <p>Sistem penerbitan artikel otonom dengan jadwal acak 24 jam, mengikuti bahasa &amp; aturan Skill Anda, pemecah paragraf otomatis &le;270 karakter, optimasi penuh Yoast SEO, serta Featured Image relevan otomatis (WebP &lt;100KB).</p>
        </div>

        <!-- Status, Live Countdown & Tombol Cek Sistem / Update -->
        <div class="gap-card gap-status-card">
            <div>
                <p style="margin:0 0 8px; font-size:14px;">
                    <strong>Status Sistem:</strong>
                    <?php if ($is_active) : ?>
                        <span class="gap-badge gap-badge-on">AKTIF</span>
                    <?php else : ?>
                        <span class="gap-badge gap-badge-off">NONAKTIF (STOP)</span>
                    <?php endif; ?>
                </p>

                <?php if ($is_active && $next_cron) : ?>
                    <p style="margin:0 0 8px; font-size:14.5px;">
                        <strong>Hitung Mundur Artikel Berikutnya:</strong>
                        <span id="gap-live-countdown" data-target="<?php echo esc_attr($next_cron); ?>" class="gap-countdown">Menghitung...</span>
                    </p>
                <?php endif; ?>

                <p style="margin:0 0 4px; font-size:13px; color:#334155;"><strong>Jadwal Terbit Berikutnya:</strong> <?php echo esc_html($next_run_str); ?></p>
                <p style="margin:0; font-size:13px; color:#475569;"><strong>Log Terakhir:</strong> <?php echo esc_html($last_log); ?></p>
            </div>

            <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
                <form method="post" style="margin:0;">
                    <?php wp_nonce_field('gap_check_update_nonce'); ?>
                    <button type="submit" name="gap_check_update_now" class="gap-btn-toggle" style="background:#2563eb;">
                        🔄 Cek Update GitHub
                    </button>
                </form>

                <form method="post" style="margin:0;">
                    <?php wp_nonce_field('gap_system_check_nonce'); ?>
                    <button type="submit" name="gap_run_system_check" class="gap-btn-toggle" style="background:#0f172a;">
                        🔍 Cek Sistem (Tes Semua API)
                    </button>
                </form>

                <form method="post" style="margin:0;">
                    <?php wp_nonce_field('gap_toggle_status_nonce'); ?>
                    <?php if ($is_active) : ?>
                        <button type="submit" name="gap_toggle_status" class="gap-btn-toggle" style="background:#dc2626;">
                            ⏹ Nonaktifkan (Stop)
                        </button>
                    <?php else : ?>
                        <button type="submit" name="gap_toggle_status" class="gap-btn-toggle" style="background:#16a34a;">
                            ▶ Aktifkan Auto-Posting
                        </button>
                    <?php endif; ?>
                </form>
            </div>
        </div>

        <?php if (is_array($system_check_results)) : ?>
            <div class="gap-card" style="border-left:5px solid #2563eb;">
                <h2 class="gap-section-title">Hasil Cek Sistem &amp; Koneksi API</h2>
                <table class="gap-table">
                    <thead>
                        <tr>
                            <th style="width:240px;">Komponen / API</th>
                            <th style="width:120px;">Status</th>
                            <th>Keterangan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($system_check_results as $name => $info) :
                            $badge_class = ($info['status'] === 'ok') ? 'gap-badge-on' : (($info['status'] === 'error') ? 'gap-badge-off' : 'gap-badge-skip');
                            $badge_text  = ($info['status'] === 'ok') ? 'NORMAL' : (($info['status'] === 'error') ? 'ERROR' : 'DILEWATI');
                        ?>
                            <tr>
                                <td><strong><?php echo esc_html($name); ?></strong></td>
                                <td><span class="gap-badge <?php echo esc_attr($badge_class); ?>"><?php echo esc_html($badge_text); ?></span></td>
                                <td><?php echo esc_html($info['detail']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <script>
        (function() {
            var el = document.getElementById('gap-live-countdown');
            if (!el) return;
            var targetTime = parseInt(el.getAttribute('data-target'), 10) * 1000;

            function pad(n) { return n < 10 ? '0' + n : n; }

            function updateCountdown() {
                var now = Date.now();
                var diff = targetTime - now;
                if (diff <= 0) {
                    el.textContent = 'Sedang memproses jadwal... (Refresh halaman)';
                    return;
                }
                var totalSec = Math.floor(diff / 1000);
                var hours = Math.floor(totalSec / 3600);
                var mins = Math.floor((totalSec % 3600) / 60);
                var secs = totalSec % 60;
                el.textContent = pad(hours) + 'j : ' + pad(mins) + 'm : ' + pad(secs) + 'd';
            }

            updateCountdown();
            setInterval(updateCountdown, 1000);
        })();
        </script>

        <!-- Laporan Mingguan, Bulanan, dan Tahunan (Scrollable + Sticky Header) -->
        <div class="gap-card">
            <h2 class="gap-section-title">Laporan Artikel yang Dihasilkan</h2>
            <div class="gap-stats-grid">
                <div class="gap-stat-box">
                    <div class="label">Mingguan (7 Hari)</div>
                    <div class="value"><?php echo esc_html(count($weekly_posts)); ?></div>
                </div>
                <div class="gap-stat-box">
                    <div class="label">Bulanan (30 Hari)</div>
                    <div class="value"><?php echo esc_html(count($monthly_posts)); ?></div>
                </div>
                <div class="gap-stat-box">
                    <div class="label">Tahunan (365 Hari)</div>
                    <div class="value"><?php echo esc_html(count($yearly_posts)); ?></div>
                </div>
            </div>

            <div class="gap-tabs">
                <a class="gap-tab <?php echo $report_tab === 'weekly' ? 'active' : ''; ?>" href="<?php echo esc_url(add_query_arg('gap_report', 'weekly', $base_page_url)); ?>">Mingguan</a>
                <a class="gap-tab <?php echo $report_tab === 'monthly' ? 'active' : ''; ?>" href="<?php echo esc_url(add_query_arg('gap_report', 'monthly', $base_page_url)); ?>">Bulanan</a>
                <a class="gap-tab <?php echo $report_tab === 'yearly' ? 'active' : ''; ?>" href="<?php echo esc_url(add_query_arg('gap_report', 'yearly', $base_page_url)); ?>">Tahunan</a>
            </div>

            <?php if (!empty($active_reports)) : ?>
                <div style="overflow-x:auto; max-height:280px; overflow-y:auto; border:1px solid #e2e8f0; border-radius:8px;">
                    <table class="gap-table">
                        <thead>
                            <tr>
                                <th style="width:150px; position:sticky; top:0; z-index:2; background:#f8fafc;">Tanggal (WITA)</th>
                                <th style="position:sticky; top:0; z-index:2; background:#f8fafc;">Judul Artikel</th>
                                <th style="width:90px; position:sticky; top:0; z-index:2; background:#f8fafc;">Status</th>
                                <th style="width:170px; position:sticky; top:0; z-index:2; background:#f8fafc;">Link</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($active_reports as $item) :
                                $item_url  = get_permalink($item->ID);
                                $edit_url  = get_edit_post_link($item->ID);
                                $post_time = get_post_time('U', true, $item);
                                $date_wita = wp_date('d M Y, H:i', $post_time, $wita_tz);
                            ?>
                                <tr>
                                    <td><?php echo esc_html($date_wita); ?></td>
                                    <td><strong><?php echo esc_html($item->post_title); ?></strong></td>
                                    <td><?php echo esc_html(ucfirst($item->post_status)); ?></td>
                                    <td>
                                        <a href="<?php echo esc_url($item_url); ?>" target="_blank" rel="noopener">Lihat Link</a>
                                        &nbsp;|&nbsp;
                                        <a href="<?php echo esc_url($edit_url); ?>">Edit</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else : ?>
                <p style="margin:0; color:#64748b; font-size:13px;">Belum ada artikel yang dihasilkan pada periode ini.</p>
            <?php endif; ?>
        </div>

        <!-- Pengaturan -->
        <div class="gap-card">
            <h2 class="gap-section-title">Pengaturan Mesin Otomasi</h2>
            <form method="post">
                <?php wp_nonce_field('gap_save_settings_nonce'); ?>
                <table class="form-table" role="presentation" style="margin-top:0;">
                    <tr>
                        <th scope="row">Status Mesin Otomasi</th>
                        <td>
                            <label>
                                <input type="checkbox" name="gap_enabled" value="1" <?php checked($enabled, '1'); ?>>
                                <strong>Aktifkan Auto-Posting Acak 24 Jam</strong>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_articles_per_day">Target Artikel per Hari</label></th>
                        <td>
                            <select name="gap_articles_per_day" id="gap_articles_per_day">
                                <?php for ($i = 1; $i <= 24; $i++) :
                                    $avg_hours = round(24 / $i, 1);
                                ?>
                                    <option value="<?php echo esc_attr($i); ?>" <?php selected($articles_per_day, $i); ?>>
                                        <?php echo esc_html($i . ' Artikel / Hari (Rata-rata tiap ~' . $avg_hours . ' jam)'); ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                            <p class="description">Sistem akan membagi 24 jam secara otomatis dengan jeda acak (±25%) agar pola terbit terlihat natural.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_api_key">Google AI Studio API Key</label></th>
                        <td>
                            <input type="text" name="gap_api_key" id="gap_api_key" value="<?php echo esc_attr($masked_key); ?>" class="regular-text" autocomplete="off" placeholder="Tempel API Key AIzaSy... di sini">
                            <?php if (!empty($saved_api_key)) : ?>
                                <label style="margin-left:10px; color:#b32d2e;">
                                    <input type="checkbox" name="gap_clear_api_key" value="1"> Hapus API Key tersimpan
                                </label>
                            <?php endif; ?>
                            <p class="description">Demi keamanan, API Key disembunyikan setelah disimpan. Biarkan apa adanya jika tidak ingin mengganti API Key.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_image_provider">Sumber Featured Image</label></th>
                        <td>
                            <select name="gap_image_provider" id="gap_image_provider">
                                <option value="api_only_random" <?php selected($image_provider, 'api_only_random'); ?>>Hanya Penyedia Gambar API - Acak (Tidak ambil dari web sendiri)</option>
                                <option value="random" <?php selected($image_provider, 'random'); ?>>Acak API + Fallback Web Sendiri (Media Library)</option>
                                <option value="auto" <?php selected($image_provider, 'auto'); ?>>Urutan Fallback (Pixabay &rarr; Pexels &rarr; Unsplash &rarr; Web Sendiri)</option>
                                <option value="pixabay" <?php selected($image_provider, 'pixabay'); ?>>Hanya Pixabay</option>
                                <option value="pexels" <?php selected($image_provider, 'pexels'); ?>>Hanya Pexels</option>
                                <option value="unsplash" <?php selected($image_provider, 'unsplash'); ?>>Hanya Unsplash</option>
                                <option value="local" <?php selected($image_provider, 'local'); ?>>Hanya Web Sendiri (Media Library Lokal - API gambar dimatikan)</option>
                            </select>
                            <p class="description">Jika memilih <strong>Hanya Web Sendiri</strong>, koneksi ke API Pixabay, Pexels, dan Unsplash tidak akan dijalankan sama sekali (API Key tetap tersimpan aman).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_pixabay_api_key">Pixabay API Key</label></th>
                        <td>
                            <input type="text" name="gap_pixabay_api_key" id="gap_pixabay_api_key" value="<?php echo esc_attr($masked_pixabay_key); ?>" class="regular-text" autocomplete="off" placeholder="Tempel Pixabay API Key di sini">
                            <?php if (!empty($saved_pixabay_key)) : ?>
                                <label style="margin-left:10px; color:#b32d2e;">
                                    <input type="checkbox" name="gap_clear_pixabay_key" value="1"> Hapus Key
                                </label>
                            <?php endif; ?>
                            <p class="description">Gratis di pixabay.com/api/docs/. Kosongkan jika tidak dipakai.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_pexels_api_key">Pexels API Key</label></th>
                        <td>
                            <input type="text" name="gap_pexels_api_key" id="gap_pexels_api_key" value="<?php echo esc_attr($masked_pexels_key); ?>" class="regular-text" autocomplete="off" placeholder="Tempel Pexels API Key di sini">
                            <?php if (!empty($saved_pexels_key)) : ?>
                                <label style="margin-left:10px; color:#b32d2e;">
                                    <input type="checkbox" name="gap_clear_pexels_key" value="1"> Hapus Key
                                </label>
                            <?php endif; ?>
                            <p class="description">Gratis di pexels.com/api/. Kosongkan jika tidak dipakai.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_unsplash_api_key">Unsplash Access Key</label></th>
                        <td>
                            <input type="text" name="gap_unsplash_api_key" id="gap_unsplash_api_key" value="<?php echo esc_attr($masked_unsplash_key); ?>" class="regular-text" autocomplete="off" placeholder="Tempel Unsplash Access Key di sini">
                            <?php if (!empty($saved_unsplash_key)) : ?>
                                <label style="margin-left:10px; color:#b32d2e;">
                                    <input type="checkbox" name="gap_clear_unsplash_key" value="1"> Hapus Key
                                </label>
                            <?php endif; ?>
                            <p class="description">Gratis di unsplash.com/developers. Kosongkan jika tidak dipakai.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_skill_prompt">Instruksi Skill Gemini</label></th>
                        <td>
                            <textarea name="gap_skill_prompt" id="gap_skill_prompt" rows="11" class="large-text" placeholder="Ketik atau tempel seluruh instruksi Skill Gemini Anda di sini..."><?php echo esc_textarea($skill_prompt); ?></textarea>
                            <p class="description">Gemini akan mengikuti 100% bahasa, gaya bahasa, jumlah kata, serta aturan yang tertulis di kolom Skill ini, menjaga 1 H1 &amp; 1 H2, paragraf otomatis &le;270 karakter, serta mengisi Yoast SEO &amp; Alt Text otomatis.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_post_author">Nama Penulis (Author)</label></th>
                        <td>
                            <?php
                            wp_dropdown_users([
                                'name'     => 'gap_post_author',
                                'id'       => 'gap_post_author',
                                'selected' => $author_id,
                                'who'      => 'authors',
                            ]);
                            ?>
                            <p class="description">Pilih akun penulis yang akan tampil sebagai penerbit artikel.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_post_category">Kategori Artikel</label></th>
                        <td>
                            <?php
                            wp_dropdown_categories([
                                'name'       => 'gap_post_category',
                                'id'         => 'gap_post_category',
                                'selected'   => $category_id,
                                'hide_empty' => 0,
                            ]);
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_media_keyword">Kata Kunci Cadangan Foto (Opsional)</label></th>
                        <td>
                            <input type="text" name="gap_media_keyword" id="gap_media_keyword" value="<?php echo esc_attr($media_keyword); ?>" class="regular-text" placeholder="Contoh: mecca kaaba mosque (dipakai jika query AI kosong)">
                            <p class="description">Dipakai sebagai cadangan jika pencarian visual otomatis dari artikel tidak menemukan foto, atau sebagai filter Media Library lokal.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gap_post_status">Status Publikasi</label></th>
                        <td>
                            <select name="gap_post_status" id="gap_post_status">
                                <option value="draft" <?php selected($post_status, 'draft'); ?>>Draft (Simpan sebagai draf untuk dicek dulu)</option>
                                <option value="publish" <?php selected($post_status, 'publish'); ?>>Publish (Langsung tayang otomatis)</option>
                            </select>
                        </td>
                    </tr>
                </table>
                <p class="submit" style="margin-bottom:0; padding-bottom:0;">
                    <input type="submit" name="gap_save_settings" class="button button-primary" value="Simpan Pengaturan & Jadwal">
                </p>
            </form>
        </div>

        <!-- Uji Coba -->
        <div class="gap-card">
            <h2 class="gap-section-title">Uji Coba Instan (1 Artikel)</h2>
            <p style="margin:0 0 12px; color:#475569; font-size:13px;">Tekan tombol di bawah untuk menguji langsung pembuatan 1 artikel lengkap sesuai Skill Anda dengan data Yoast SEO, Featured Image WebP &lt;100KB, dan Alt Text otomatis sekarang juga.</p>
            <form method="post">
                <?php wp_nonce_field('gap_manual_test_nonce'); ?>
                <input type="submit" name="gap_run_manual_test" class="button button-secondary" value="Tes Generate 1 Artikel Sekarang">
            </form>
        </div>

        <div class="gap-footer">made by kaka malik</div>
    </div>
    <?php
}

// 3. Penjadwalan Acak Natural Berdasarkan Target Artikel per Hari
function gap_schedule_next_random_slot() {
    if (get_option('gap_enabled', '0') !== '1') {
        return;
    }

    $articles_per_day = max(1, min(24, absint(get_option('gap_articles_per_day', 8))));
    $base_interval    = (int) round(86400 / $articles_per_day);
    $jitter           = (int) round($base_interval * 0.25);

    $min_delay     = max(900, $base_interval - $jitter);
    $max_delay     = max($min_delay + 600, $base_interval + $jitter);
    $delay_seconds = wp_rand($min_delay, $max_delay);

    if (!wp_next_scheduled('gap_autonomous_random_cron')) {
        wp_schedule_single_event(time() + $delay_seconds, 'gap_autonomous_random_cron');
    }
}

add_action('init', function() {
    if (get_option('gap_enabled', '0') === '1' && !wp_next_scheduled('gap_autonomous_random_cron')) {
        gap_schedule_next_random_slot();
    }
});

add_action('gap_autonomous_random_cron', function() {
    $result = gap_run_autonomous_article_generator(false);
    if (strpos($result, 'high demand') !== false || strpos($result, '503') !== false) {
        wp_schedule_single_event(time() + 900, 'gap_autonomous_random_cron');
    } else {
        gap_schedule_next_random_slot();
    }
});

// 4. Ambil Daftar URL Artikel Nyata untuk Internal Link (Anti-404)
function gap_get_real_internal_links($limit = 12) {
    $posts = get_posts([
        'post_type'      => ['post', 'page'],
        'post_status'    => 'publish',
        'posts_per_page' => $limit,
        'orderby'        => 'rand',
    ]);

    if (empty($posts)) {
        return 'No other published pages yet. Link to the homepage: ' . home_url('/');
    }

    $list = [];
    foreach ($posts as $item) {
        $list[] = '- Title: "' . sanitize_text_field($item->post_title) . '" | URL: ' . esc_url(get_permalink($item->ID));
    }
    return implode("\n", $list);
}

// 5A. Ambil 1 Gambar Asli Secara Acak dari Media Library Lokal
function gap_pick_random_featured_image($keyword = '') {
    $args = [
        'post_type'      => 'attachment',
        'post_mime_type' => ['image/jpeg', 'image/png', 'image/webp'],
        'post_status'    => 'inherit',
        'posts_per_page' => 1,
        'orderby'        => 'rand',
        'fields'         => 'ids',
    ];

    if (!empty($keyword)) {
        $args['s'] = $keyword;
    }

    $attachments = get_posts($args);
    return !empty($attachments) ? absint($attachments[0]) : 0;
}

// 5B. Unduh Gambar dari URL, Resize Maks 1000px, Konversi ke WebP & Kompres Otomatis < 100 KB
function gap_download_and_save_webp_under_100kb($image_url, $post_id, $alt_text) {
    if (empty($image_url)) {
        return 0;
    }

    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $tmp_file = download_url($image_url, 25);
    if (is_wp_error($tmp_file)) {
        return 0;
    }

    $upload_dir = wp_upload_dir();
    $slug       = sanitize_title($alt_text);
    if (empty($slug)) {
        $slug = 'featured-image';
    }
    $webp_filename = wp_unique_filename($upload_dir['path'], $slug . '-' . wp_rand(100, 999) . '.webp');
    $webp_path     = trailingslashit($upload_dir['path']) . $webp_filename;

    $editor = wp_get_image_editor($tmp_file);
    @unlink($tmp_file);

    if (is_wp_error($editor)) {
        return 0;
    }

    $editor->resize(1000, 667, false);

    $max_bytes = 100 * 1024;
    $saved     = false;

    foreach ([80, 70, 60, 50, 40, 30] as $quality) {
        $editor->set_quality($quality);
        $result = $editor->save($webp_path, 'image/webp');
        if (!is_wp_error($result) && file_exists($webp_path)) {
            $saved = true;
            if (filesize($webp_path) <= $max_bytes) {
                break;
            }
        }
    }

    if ($saved && filesize($webp_path) > $max_bytes) {
        $editor->resize(800, 533, false);
        $editor->set_quality(55);
        $editor->save($webp_path, 'image/webp');
    }

    if (!$saved || !file_exists($webp_path)) {
        return 0;
    }

    $attachment = [
        'post_mime_type' => 'image/webp',
        'post_title'     => sanitize_text_field($alt_text),
        'post_content'   => '',
        'post_status'    => 'inherit',
    ];

    $attachment_id = wp_insert_attachment($attachment, $webp_path, $post_id);
    if (is_wp_error($attachment_id)) {
        @unlink($webp_path);
        return 0;
    }

    $attach_data = wp_generate_attachment_metadata($attachment_id, $webp_path);
    wp_update_attachment_metadata($attachment_id, $attach_data);
    update_post_meta($attachment_id, '_wp_attachment_image_alt', sanitize_text_field($alt_text));

    return absint($attachment_id);
}

// 5C. Cari URL Gambar di Pixabay
function gap_search_pixabay_image_url($query, $api_key) {
    if (empty($api_key) || empty($query)) {
        return '';
    }
    $url = add_query_arg([
        'key'         => $api_key,
        'q'           => urlencode($query),
        'image_type'  => 'photo',
        'orientation' => 'horizontal',
        'safesearch'  => 'true',
        'per_page'    => 10,
    ], 'https://pixabay.com/api/');

    $response = wp_remote_get($url, ['timeout' => 20]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return '';
    }
    $data = json_decode(wp_remote_retrieve_body($response), true);
    $hits = $data['hits'] ?? [];
    if (empty($hits)) {
        return '';
    }
    $picked = $hits[array_rand($hits)];
    return $picked['largeImageURL'] ?? ($picked['webformatURL'] ?? '');
}

// 5D. Cari URL Gambar di Pexels
function gap_search_pexels_image_url($query, $api_key) {
    if (empty($api_key) || empty($query)) {
        return '';
    }
    $url = add_query_arg([
        'query'       => urlencode($query),
        'orientation' => 'landscape',
        'per_page'    => 10,
    ], 'https://api.pexels.com/v1/search');

    $response = wp_remote_get($url, [
        'headers' => ['Authorization' => $api_key],
        'timeout' => 20,
    ]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return '';
    }
    $data   = json_decode(wp_remote_retrieve_body($response), true);
    $photos = $data['photos'] ?? [];
    if (empty($photos)) {
        return '';
    }
    $picked = $photos[array_rand($photos)];
    return $picked['src']['large'] ?? '';
}

// 5E. Cari URL Gambar di Unsplash
function gap_search_unsplash_image_url($query, $access_key) {
    if (empty($access_key) || empty($query)) {
        return '';
    }
    $url = add_query_arg([
        'query'       => urlencode($query),
        'orientation' => 'landscape',
        'per_page'    => 10,
    ], 'https://api.unsplash.com/search/photos');

    $response = wp_remote_get($url, [
        'headers' => ['Authorization' => 'Client-ID ' . $access_key],
        'timeout' => 20,
    ]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return '';
    }
    $data    = json_decode(wp_remote_retrieve_body($response), true);
    $results = $data['results'] ?? [];
    if (empty($results)) {
        return '';
    }
    $picked = $results[array_rand($results)];
    return $picked['urls']['regular'] ?? '';
}

// 5F. Pengatur Multi-Provider Featured Image (Hormati Pilihan Hanya API vs Fallback Lokal vs Web Sendiri)
function gap_resolve_featured_image($post_id, $visual_query, $focus_kw, $media_keyword, $alt_text) {
    $provider = get_option('gap_image_provider', 'api_only_random');

    // Jika user memilih Hanya Web Sendiri, langsung ambil dari Media Library & STOP (API tidak dipanggil)
    if ($provider === 'local') {
        $local_id = gap_pick_random_featured_image($media_keyword);
        return [
            'id'     => $local_id,
            'source' => ($local_id > 0) ? 'Media Library Lokal' : 'Kosong',
        ];
    }

    $pixabay_key  = trim(get_option('gap_pixabay_api_key', ''));
    $pexels_key   = trim(get_option('gap_pexels_api_key', ''));
    $unsplash_key = trim(get_option('gap_unsplash_api_key', ''));

    // Urutan kata kunci pencarian agar gambar selalu relevan dengan artikel
    $candidate_queries = array_values(array_unique(array_filter([
        trim($visual_query),
        trim($focus_kw),
        trim($media_keyword),
    ])));

    $available = [];
    if (!empty($pixabay_key))  $available[] = 'pixabay';
    if (!empty($pexels_key))   $available[] = 'pexels';
    if (!empty($unsplash_key)) $available[] = 'unsplash';

    $order = [];
    if (($provider === 'api_only_random' || $provider === 'random') && !empty($available)) {
        shuffle($available);
        $order = $available;
    } elseif ($provider === 'auto') {
        $order = ['pixabay', 'pexels', 'unsplash'];
    } elseif (in_array($provider, ['pixabay', 'pexels', 'unsplash'], true)) {
        $order = [$provider];
    }

    foreach ($candidate_queries as $query_to_use) {
        foreach ($order as $p) {
            $img_url = '';
            if ($p === 'pixabay' && !empty($pixabay_key)) {
                $img_url = gap_search_pixabay_image_url($query_to_use, $pixabay_key);
            } elseif ($p === 'pexels' && !empty($pexels_key)) {
                $img_url = gap_search_pexels_image_url($query_to_use, $pexels_key);
            } elseif ($p === 'unsplash' && !empty($unsplash_key)) {
                $img_url = gap_search_unsplash_image_url($query_to_use, $unsplash_key);
            }

            if (!empty($img_url)) {
                $attach_id = gap_download_and_save_webp_under_100kb($img_url, $post_id, $alt_text);
                if ($attach_id > 0) {
                    return [
                        'id'     => $attach_id,
                        'source' => ucfirst($p) . " WebP <100KB (Query: \"{$query_to_use}\")",
                    ];
                }
            }
        }
    }

    // Jika mode mengunci HANYA API, JANGAN mengambil gambar dari website sendiri
    if (in_array($provider, ['api_only_random', 'pixabay', 'pexels', 'unsplash'], true)) {
        return [
            'id'     => 0,
            'source' => 'Tidak ditemukan di API (Mode API Only - tidak ambil web sendiri)',
        ];
    }

    // Fallback terakhir hanya untuk mode 'random' / 'auto'
    $local_id = gap_pick_random_featured_image($media_keyword);
    return [
        'id'     => $local_id,
        'source' => ($local_id > 0) ? 'Media Library Lokal (Fallback)' : 'Kosong',
    ];
}

// 6. Pemecah Paragraf Otomatis: Memastikan 0 Paragraf Melebihi 270 Karakter
function gap_enforce_paragraph_length($html, $max_chars = 265) {
    return preg_replace_callback('/<p(\b[^>]*)>(.*?)<\/p>/is', function($matches) use ($max_chars) {
        $attrs      = $matches[1];
        $inner_html = trim($matches[2]);
        $plain_len  = mb_strlen(trim(wp_strip_all_tags($inner_html)), 'UTF-8');

        if ($plain_len <= $max_chars) {
            return '<p' . $attrs . '>' . $inner_html . '</p>';
        }

        $sentences = preg_split('/(?<=[.!?])\s+(?![^<]*>)/u', $inner_html, -1, PREG_SPLIT_NO_EMPTY);
        if (count($sentences) <= 1) {
            return '<p' . $attrs . '>' . $inner_html . '</p>';
        }

        $chunks  = [];
        $current = '';

        foreach ($sentences as $sentence) {
            $candidate     = ($current === '') ? $sentence : ($current . ' ' . $sentence);
            $candidate_len = mb_strlen(trim(wp_strip_all_tags($candidate)), 'UTF-8');

            if ($candidate_len <= $max_chars) {
                $current = $candidate;
            } else {
                if ($current !== '') {
                    $chunks[] = '<p' . $attrs . '>' . trim($current) . '</p>';
                }
                $current = $sentence;
            }
        }

        if ($current !== '') {
            $chunks[] = '<p' . $attrs . '>' . trim($current) . '</p>';
        }

        return implode("\n\n", $chunks);
    }, $html);
}

// 7. Penegak Struktur Heading Ketat (Anti-Double H1 & H2) & Pembersih Karakter
function gap_sanitize_strict_structure($html) {
    $html = str_replace(['—', '–'], '-', $html);
    $html = preg_replace('/<h1(\b[^>]*)>/i', '<h2$1>', $html);
    $html = preg_replace('/<\/h1>/i', '</h2>', $html);

    $h2_count = 0;
    $html = preg_replace_callback('/<(\/?)h2(\b[^>]*)>/i', function($matches) use (&$h2_count) {
        $is_closing = ($matches[1] === '/');
        $attrs      = $matches[2];
        if (!$is_closing) {
            $h2_count++;
        }
        if ($h2_count > 1) {
            return '<' . ($is_closing ? '/' : '') . 'h3' . $attrs . '>';
        }
        return $matches[0];
    }, $html);

    $html = gap_enforce_paragraph_length($html, 265);
    return $html;
}

// 8. Mesin Utama Generasi Artikel + Yoast SEO + Featured Image + Alt Text
function gap_run_autonomous_article_generator($is_manual = false) {
    $api_key       = trim(get_option('gap_api_key', ''));
    $skill_prompt  = get_option('gap_skill_prompt', '');
    $post_status   = get_option('gap_post_status', 'draft');
    $category_id   = absint(get_option('gap_post_category', 1));
    $author_id     = absint(get_option('gap_post_author', 1));
    $media_keyword = get_option('gap_media_keyword', '');

    if (empty($api_key) || empty($skill_prompt)) {
        $msg = current_time('mysql') . ' - Gagal: API Key atau Instruksi Skill belum diisi.';
        update_option('gap_last_log', $msg, false);
        return $msg;
    }

    $recent_posts = get_posts([
        'numberposts' => 30,
        'post_status' => ['publish', 'draft', 'future'],
    ]);
    $used_titles = [];
    foreach ($recent_posts as $rp) {
        $used_titles[] = '- ' . $rp->post_title;
    }
    $avoid_titles_block = !empty($used_titles)
        ? "EXISTING ARTICLE TITLES (STRICTLY AVOID REPEATING THESE TOPICS OR ANGLES):\n" . implode("\n", $used_titles)
        : "No previous articles exist. Start with an engaging, original topic based on your persona.";

    $internal_links_block = gap_get_real_internal_links(12);

    $system_instruction = $skill_prompt . "\n\n" .
        "STRICT TECHNICAL SEO & OUTPUT RULES (100% MANDATORY):\n" .
        "1. FOLLOW SKILL LANGUAGE & STYLE: Write the ENTIRE output (post_title, seo_title, focus_keyphrase, meta_description, image_alt_text, and html_content) strictly in the EXACT language, tone, persona, word count, and transition words specified in the Skill instructions above. Do NOT switch languages.\n" .
        "2. STRICT HEADING RULE (NO DOUBLE H1 OR H2): Only ONE H1 exists (which is post_title; NEVER put <h1> inside html_content). Only ONE <h2> tag is allowed in the entire html_content (do NOT create multiple <h2> tags). Use <h3> tags for all subsequent subsections.\n" .
        "3. STRICT PARAGRAPH & READABILITY RULES: Follow the paragraph length, sentence length, active voice, and transition word rules specified in the Skill instructions above.\n" .
        "4. YOAST SEO GREEN & ALT TEXT:\n" .
        "   - Choose 1 'focus_keyphrase' (2-4 main words) in the EXACT language specified by the Skill.\n" .
        "   - Choose 1 concrete, visual English 'image_search_query' (2-3 generic visual nouns, e.g., 'kaaba mecca mosque' or 'tropical lagoon island') ONLY for searching stock photos on Pixabay/Pexels/Unsplash.\n" .
        "   - Include 'focus_keyphrase' naturally in: (a) 'post_title', (b) 'seo_title' (50-60 characters), (c) 'meta_description' (140-155 characters with a compelling hook), (d) the first paragraph of the article, and (e) the single <h2> subheading.\n" .
        "   - If any <img> tag is included inside html_content, populate its alt=\"...\" attribute descriptively in the Skill's language containing the 'focus_keyphrase'.\n" .
        "   - Insert 1 or 2 INTERNAL LINKS naturally using <a href=\"URL\">anchor text</a> ONLY from the verified website URLs below (never invent internal URLs):\n" .
        $internal_links_block . "\n" .
        "   - Insert 1 relevant OUTBOUND LINK to an authoritative, real external source formatted as <a href=\"https://...\" target=\"_blank\" rel=\"noopener\">anchor text</a>.\n" .
        "5. OUTPUT FORMAT MUST BE PURE VALID JSON with these exact keys:\n" .
        "{\n" .
        "  \"post_title\": \"Main Article Title (H1) in the Skill's language\",\n" .
        "  \"seo_title\": \"SEO Title for Google (50-60 characters) in the Skill's language\",\n" .
        "  \"focus_keyphrase\": \"focus keyphrase in the Skill's language\",\n" .
        "  \"meta_description\": \"Compelling meta description 140-155 characters containing focus keyphrase in the Skill's language\",\n" .
        "  \"image_alt_text\": \"Descriptive alt text containing the focus keyphrase in the Skill's language\",\n" .
        "  \"image_search_query\": \"2-3 English visual nouns matching article topic for stock photo API\",\n" .
        "  \"html_content\": \"<p>Opening paragraph...</p><h2>Single H2 Subheading...</h2><p>Paragraph...</p><h3>Subsection...</h3><p>Clean HTML content following Skill instructions without html/head/body/h1 tags...</p>\"\n" .
        "}";

    $user_prompt = "Write 1 brand-new, original article now strictly following EVERY rule, language, word count, and tone defined in the Skill instructions above. Enforce strictly 1 <h2> only and return ONLY the requested valid JSON.\n\n" . $avoid_titles_block;

    $payload = [
        'system_instruction' => [
            'parts' => [['text' => $system_instruction]]
        ],
        'contents' => [
            ['parts' => [['text' => $user_prompt]]]
        ],
        'generationConfig' => [
            'temperature'      => 0.85,
            'maxOutputTokens'  => 2800,
            'responseMimeType' => 'application/json',
        ]
    ];

    $model_name = 'gemini-3.5-flash-lite';
    $protocol   = 'https' . '://';
    $api_host   = 'generativelanguage.googleapis.com/v1beta/models/' . $model_name . ':generateContent';
    $endpoint   = $protocol . $api_host . '?key=' . rawurlencode($api_key);

    $retry_waits = [3, 6, 0];
    $json_text   = '';
    $last_err    = 'Respons kosong dari Gemini API.';

    foreach ($retry_waits as $wait_seconds) {
        $response = wp_remote_post($endpoint, [
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode($payload),
            'timeout' => 55,
        ]);

        if (is_wp_error($response)) {
            $last_err = 'Error koneksi API: ' . $response->get_error_message();
            if ($wait_seconds > 0) {
                sleep($wait_seconds);
            }
            continue;
        }

        $http_code = wp_remote_retrieve_response_code($response);
        $body_raw  = wp_remote_retrieve_body($response);
        $api_data  = json_decode($body_raw, true);
        $candidate = $api_data['candidates'][0]['content']['parts'][0]['text'] ?? '';

        if ($http_code === 200 && !empty($candidate)) {
            $json_text = $candidate;
            break;
        }

        $last_err = $api_data['error']['message'] ?? ('HTTP ' . $http_code . ' dari model ' . $model_name);
        if ($wait_seconds > 0) {
            sleep($wait_seconds);
        }
    }

    if (empty($json_text)) {
        $msg = current_time('mysql') . ' - Gagal API: ' . $last_err;
        update_option('gap_last_log', $msg, false);
        return $msg;
    }

    $json_text = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($json_text));
    $article   = json_decode($json_text, true);
    if (!is_array($article) || empty($article['post_title']) || empty($article['html_content'])) {
        $msg = current_time('mysql') . ' - Gagal memproses struktur JSON dari Gemini.';
        update_option('gap_last_log', $msg, false);
        return $msg;
    }

    $clean_title    = str_replace(['—', '–'], '-', sanitize_text_field($article['post_title']));
    $raw_html       = gap_sanitize_strict_structure($article['html_content']);
    $clean_content  = wp_kses_post($raw_html);
    $focus_kw       = sanitize_text_field($article['focus_keyphrase'] ?? '');
    $seo_title      = str_replace(['—', '–'], '-', sanitize_text_field($article['seo_title'] ?? $clean_title));
    $meta_desc      = str_replace(['—', '–'], '-', sanitize_text_field($article['meta_description'] ?? ''));
    $img_alt_text   = sanitize_text_field($article['image_alt_text'] ?? $focus_kw);
    $visual_query   = sanitize_text_field($article['image_search_query'] ?? '');

    if (!empty($focus_kw) && stripos($img_alt_text, $focus_kw) === false) {
        $img_alt_text = $focus_kw . ' - ' . $img_alt_text;
    }

    $post_id = wp_insert_post([
        'post_title'    => $clean_title,
        'post_content'  => $clean_content,
        'post_status'   => $post_status,
        'post_author'   => $author_id,
        'post_category' => [$category_id],
    ], true);

    if (is_wp_error($post_id)) {
        $msg = current_time('mysql') . ' - Gagal menyimpan post: ' . $post_id->get_error_message();
        update_option('gap_last_log', $msg, false);
        return $msg;
    }

    update_post_meta($post_id, '_gap_generated', '1');

    if (!empty($focus_kw)) {
        update_post_meta($post_id, '_yoast_wpseo_focuskw', $focus_kw);
    }
    if (!empty($seo_title)) {
        update_post_meta($post_id, '_yoast_wpseo_title', $seo_title);
    }
    if (!empty($meta_desc)) {
        update_post_meta($post_id, '_yoast_wpseo_metadesc', $meta_desc);
    }
    update_post_meta($post_id, '_yoast_wpseo_linkdex', 80);
    update_post_meta($post_id, '_yoast_wpseo_content_score', 80);

    global $wpdb;
    $indexable_table = $wpdb->prefix . 'yoast_indexable';
    if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $indexable_table)) === $indexable_table) {
        $wpdb->update(
            $indexable_table,
            [
                'primary_focus_keyword_score' => 80,
                'readability_score'           => 80,
            ],
            [
                'object_id'   => $post_id,
                'object_type' => 'post',
            ]
        );
    }

    // Ambil Featured Image otomatis dengan 5 argumen lengkap (termasuk $focus_kw)
    $img_result = gap_resolve_featured_image($post_id, $visual_query, $focus_kw, $media_keyword, $img_alt_text);
    $thumb_id   = $img_result['id'];
    $thumb_src  = $img_result['source'];
    $thumb_log  = "Tanpa Featured Image [{$thumb_src}]";

    if ($thumb_id > 0) {
        set_post_thumbnail($post_id, $thumb_id);
        if (!empty($img_alt_text)) {
            update_post_meta($thumb_id, '_wp_attachment_image_alt', $img_alt_text);
        }
        $thumb_log = "Featured Image ID #{$thumb_id} [{$thumb_src}] (Alt: \"{$img_alt_text}\")";
    }

    $tag_mode = $is_manual ? '[Tes Manual] ' : '[Auto 24J] ';
    $msg = current_time('mysql') . " - {$tag_mode}Berhasil ({$model_name}): \"{$clean_title}\" | Keyphrase: \"{$focus_kw}\" | {$thumb_log}";
    update_option('gap_last_log', $msg, false);
    return $msg;
}

// 9. Sistem Auto-Update Plugin dari GitHub Releases
add_filter('pre_set_site_transient_update_plugins', function ($transient) {
    if (empty($transient->checked)) {
        return $transient;
    }

    $release = gap_fetch_github_release(false);
    if (empty($release['tag_name']) || !empty($release['error'])) {
        return $transient;
    }

    $remote_version = ltrim($release['tag_name'], 'vV');

    // Ambil URL file .zip yang diunggah di Assets Release
    $download_url = $release['zipball_url'] ?? '';
    if (!empty($release['assets']) && is_array($release['assets'])) {
        foreach ($release['assets'] as $asset) {
            if (isset($asset['browser_download_url']) && substr($asset['browser_download_url'], -4) === '.zip') {
                $download_url = $asset['browser_download_url'];
                break;
            }
        }
    }

    if (version_compare(GAP_PLUGIN_VERSION, $remote_version, '<') && !empty($download_url)) {
        $transient->response[GAP_PLUGIN_SLUG] = (object) [
            'slug'        => dirname(GAP_PLUGIN_SLUG),
            'plugin'      => GAP_PLUGIN_SLUG,
            'new_version' => $remote_version,
            'url'         => $release['html_url'] ?? '',
            'package'     => $download_url,
        ];
    }

    return $transient;
});

// Tampilkan informasi versi saat tombol "View version details" diklik
add_filter('plugins_api', function ($result, $action, $args) {
    if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== dirname(GAP_PLUGIN_SLUG)) {
        return $result;
    }

    $release = gap_fetch_github_release(false);
    if (empty($release['tag_name']) || !empty($release['error'])) {
        return $result;
    }

    $remote_version = ltrim($release['tag_name'], 'vV');
    return (object) [
        'name'          => 'Aplikasi Auto Posting By Kaka Malik',
        'slug'          => dirname(GAP_PLUGIN_SLUG),
        'version'       => $remote_version,
        'author'        => 'Kaka Malik',
        'homepage'      => $release['html_url'] ?? '',
        'sections'      => [
            'description' => 'Pembaruan otomatis langsung dari repository GitHub.',
            'changelog'   => nl2br(esc_html($release['body'] ?? 'Pembaruan versi terbaru.')),
        ],
        'download_link' => $release['zipball_url'] ?? '',
    ];
}, 10, 3);

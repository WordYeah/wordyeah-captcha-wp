<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Admin;

use WordYeah\Captcha\AntiSpamClient;
use WordYeah\Captcha\Options;

/**
 * Diagnostics tab rendering, 7-day SVG chart, emergency bypass guide,
 * and reusable constant-lock-aware form field helpers for SettingsPage.
 */
trait SettingsDiagnosticsTrait
{
    private function renderDiagnosticsTab(): void
    {
        $stats    = $this->options->getStats7d();
        $settings = $this->options->all();
        $hasData  = !empty($stats['has_data']);

        $t        = $stats['totals'];
        $verified = (int) ($t['verified'] ?? 0);
        $blocked  = (int) ($t['rejected'] ?? 0) + (int) ($t['honeypot_blocked'] ?? 0) + (int) ($t['timing_blocked'] ?? 0);
        $degraded = (int) ($t['degraded'] ?? 0);
        $total    = $verified + $blocked + $degraded;

        $passSub = $total > 0
            /* translators: %s: pass percentage formatted to 1 decimal place */
            ? sprintf(__('通过率 %.1f%%', 'wordyeah-captcha'), ($verified / $total) * 100)
            : __('暂无记录', 'wordyeah-captcha');

        echo '<div class="wy-summary-strip" aria-label="' . esc_attr__('近 7 天核心统计', 'wordyeah-captcha') . '">';
        echo $this->summaryItem(__('总核验', 'wordyeah-captcha'), $hasData ? (string) $total : '—', __('近 7 天累计', 'wordyeah-captcha'), !$hasData);
        echo $this->summaryItem(__('已通过', 'wordyeah-captcha'), $hasData ? (string) $verified : '—', $passSub, !$hasData);
        echo $this->summaryItem(__('已拦截', 'wordyeah-captcha'), $hasData ? (string) $blocked : '—', __('含蜜罐与极速拦截', 'wordyeah-captcha'), !$hasData);
        echo $this->summaryItem(__('超时降级', 'wordyeah-captcha'), $hasData ? (string) $degraded : '—', __('上游不可达回退', 'wordyeah-captcha'), !$hasData);
        echo '</div>';

        $captchaCircuitOpen  = $this->verifier->isCircuitOpen();
        $antiSpamEnabled     = !empty($settings['antispam_enabled']);
        $antiSpamCircuitOpen = $antiSpamEnabled
            && function_exists('get_transient')
            && get_transient(AntiSpamClient::CIRCUIT_OPEN_KEY) !== false;

        echo '<div class="wy-card">';
        echo '<div class="wy-section-head">'
            . '<h2 class="wy-section-title">' . esc_html__('接口连通检测', 'wordyeah-captcha') . '</h2>'
            . '<button type="button" class="wy-btn wy-btn-secondary" id="wy-run-check">' . esc_html__('测试接口连通', 'wordyeah-captcha') . '</button>'
            . '</div>';
        echo '<p class="wy-section-note">'
            . esc_html__('实时探测当前模式下的签发、校验及已启用的反垃圾接口，不在浏览器中暴露密钥。', 'wordyeah-captcha')
            . '</p>';

        echo '<div class="wy-cb-strip">';
        echo '<span class="wy-cb-pill ' . ($captchaCircuitOpen ? 'is-open' : 'is-closed') . '">'
            . esc_html($captchaCircuitOpen
                ? __('人机验证熔断保护中（约 60 秒后自动恢复）', 'wordyeah-captcha')
                : __('人机验证熔断状态：正常', 'wordyeah-captcha'))
            . '</span>';
        if ($antiSpamEnabled) {
            echo '<span class="wy-cb-pill ' . ($antiSpamCircuitOpen ? 'is-open' : 'is-closed') . '">'
                . esc_html($antiSpamCircuitOpen
                    ? __('反垃圾熔断保护中（约 30 秒后自动恢复）', 'wordyeah-captcha')
                    : __('反垃圾熔断状态：正常', 'wordyeah-captcha'))
                . '</span>';
        }
        echo '</div>';

        echo '<div id="wy-check-output" class="wy-check-output" aria-live="polite"></div>';
        echo '</div>';

        echo '<div class="wy-card">';
        echo '<div class="wy-section-head">'
            . '<h2 class="wy-section-title">' . esc_html__('近 7 天验证趋势', 'wordyeah-captcha') . '</h2>'
            . '<button type="button" class="wy-btn wy-btn-ghost" id="wy-reset-stats">' . esc_html__('清空计数', 'wordyeah-captcha') . '</button>'
            . '</div>';

        echo '<div id="wy-reset-confirm" class="wy-inline-confirm" hidden role="region" aria-label="' . esc_attr__('确认清空统计', 'wordyeah-captcha') . '">'
            . '<span class="wy-inline-confirm-text">' . esc_html__('确认清空近 7 天所有验证统计记录？清空后无法恢复。', 'wordyeah-captcha') . '</span>'
            . '<span class="wy-inline-confirm-actions">'
            . '<button type="button" class="wy-btn wy-btn-danger" id="wy-reset-confirm-yes">' . esc_html__('确认清空', 'wordyeah-captcha') . '</button>'
            . '<button type="button" class="wy-btn wy-btn-secondary" id="wy-reset-confirm-cancel">' . esc_html__('取消', 'wordyeah-captcha') . '</button>'
            . '</span>'
            . '</div>';
        echo '<div id="wy-reset-status" class="wy-inline-status" aria-live="polite"></div>';

        if (!$hasData) {
            echo '<p class="wy-empty">' . esc_html__('近 7 天暂无校验记录，受保护表单收到提交后将按日自动统计。', 'wordyeah-captcha') . '</p>';
        } else {
            echo $this->renderStatsSvg($stats['days']);
            echo '<div class="wy-table-wrap"><table class="wy-stat-table"><thead><tr>'
                . '<th>' . esc_html__('日期', 'wordyeah-captcha') . '</th>'
                . '<th>' . esc_html__('总核验', 'wordyeah-captcha') . '</th>'
                . '<th>' . esc_html__('已通过', 'wordyeah-captcha') . '</th>'
                . '<th>' . esc_html__('已拦截', 'wordyeah-captcha') . '</th>'
                . '<th>' . esc_html__('超时降级', 'wordyeah-captcha') . '</th>'
                . '</tr></thead><tbody>';
            foreach ($stats['days'] as $day) {
                $dVerified = (int) $day['verified'];
                $dBlocked  = (int) $day['rejected'] + (int) $day['honeypot_blocked'] + (int) $day['timing_blocked'];
                $dDegraded = (int) $day['degraded'];
                $dTotal    = $dVerified + $dBlocked + $dDegraded;
                echo '<tr>'
                    . '<td>' . esc_html((string) $day['date']) . '</td>'
                    . '<td>' . $dTotal . '</td>'
                    . '<td>' . $dVerified . '</td>'
                    . '<td>' . $dBlocked . '</td>'
                    . '<td>' . $dDegraded . '</td>'
                    . '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';

        echo '<div class="wy-card">';
        echo '<div class="wy-section-head">'
            . '<h2 class="wy-section-title">' . esc_html__('应急逃生开关', 'wordyeah-captcha') . '</h2>'
            . (Options::isBypassed()
                ? '<span class="wy-cb-pill is-open">' . esc_html__('已启用', 'wordyeah-captcha') . '</span>'
                : '<span class="wy-cb-pill is-closed">' . esc_html__('未启用', 'wordyeah-captcha') . '</span>')
            . '</div>';
        echo '<p class="wy-section-note">'
            . esc_html__('若因密钥填错或外部网络异常导致无法登录后台，可在站点根目录 wp-config.php 中临时添加以下常量跳过登录与认证表单验证，排查恢复后请及时删除：', 'wordyeah-captcha')
            . '</p>';
        echo '<div class="wy-code-row">'
            . '<span>wp-config.php</span>'
            . '<code>define( \'WORDYEAH_CAPTCHA_BYPASS\', true );</code>'
            . '</div>';
        echo '</div>';
    }

    /**
     * Render a minimal native SVG 7-day stacked bar chart (strict CSP safe, zero inline styles).
     *
     * @param array<int, array<string, mixed>> $days
     */
    private function renderStatsSvg(array $days): string
    {
        $maxVal = 1;
        $series = [];
        foreach ($days as $day) {
            $v = (int) $day['verified'];
            $b = (int) $day['rejected'] + (int) $day['honeypot_blocked'] + (int) $day['timing_blocked'];
            $d = (int) $day['degraded'];
            $t = $v + $b + $d;
            if ($t > $maxVal) {
                $maxVal = $t;
            }
            $dateStr  = (string) $day['date'];
            $series[] = [
                'date'     => $dateStr,
                'short'    => strlen($dateStr) >= 10 ? substr($dateStr, 5) : $dateStr,
                'verified' => $v,
                'blocked'  => $b,
                'degraded' => $d,
                'total'    => $t,
            ];
        }

        $width     = 700;
        $height    = 148;
        $padTop    = 12;
        $padBottom = 26;
        $plotH     = $height - $padTop - $padBottom;
        $colW      = $width / max(1, count($series));
        $barW      = 22;

        $svg = '<div class="wy-chart-wrap">'
            . '<div class="wy-chart-legend">'
            . '<span class="wy-legend-item"><span class="wy-legend-dot wy-legend-verified"></span>' . esc_html__('已通过', 'wordyeah-captcha') . '</span>'
            . '<span class="wy-legend-item"><span class="wy-legend-dot wy-legend-blocked"></span>' . esc_html__('已拦截', 'wordyeah-captcha') . '</span>'
            . '<span class="wy-legend-item"><span class="wy-legend-dot wy-legend-degraded"></span>' . esc_html__('超时降级', 'wordyeah-captcha') . '</span>'
            . '</div>'
            . '<svg class="wy-chart-svg" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . esc_attr__('近 7 天验证统计柱状图', 'wordyeah-captcha') . '">';

        $midY  = $padTop + (int) round($plotH / 2);
        $baseY = $padTop + $plotH;
        $svg  .= '<line x1="0" y1="' . $midY . '" x2="' . $width . '" y2="' . $midY . '" stroke="#efeff3" stroke-width="1" />'
            . '<line x1="0" y1="' . $baseY . '" x2="' . $width . '" y2="' . $baseY . '" stroke="#e5e5ea" stroke-width="1" />';

        foreach ($series as $idx => $item) {
            $cx = ($idx + 0.5) * $colW;
            $x  = round($cx - ($barW / 2), 1);

            $hVerified = ($item['verified'] / $maxVal) * $plotH;
            $hBlocked  = ($item['blocked'] / $maxVal) * $plotH;
            $hDegraded = ($item['degraded'] / $maxVal) * $plotH;

            $cursorY = $baseY;
            $title   = sprintf(
                /* translators: 1: date string, 2: total checks, 3: verified count, 4: blocked count, 5: degraded count */
                __('%1$s：总核验 %2$d（通过 %3$d，拦截 %4$d，降级 %5$d）', 'wordyeah-captcha'),
                $item['date'],
                $item['total'],
                $item['verified'],
                $item['blocked'],
                $item['degraded']
            );

            $svg .= '<g><title>' . esc_html($title) . '</title>';
            if ($item['total'] === 0) {
                $svg .= '<rect x="' . $x . '" y="' . ($baseY - 2) . '" width="' . $barW . '" height="2" rx="1" fill="#e5e5ea" />';
            } else {
                if ($hVerified > 0) {
                    $h       = max(2.0, round($hVerified, 1));
                    $cursorY = round($cursorY - $h, 1);
                    $svg    .= '<rect x="' . $x . '" y="' . $cursorY . '" width="' . $barW . '" height="' . $h . '" rx="2" fill="#3858e9" />';
                }
                if ($hBlocked > 0) {
                    $h       = max(2.0, round($hBlocked, 1));
                    $cursorY = round($cursorY - $h, 1);
                    $svg    .= '<rect x="' . $x . '" y="' . $cursorY . '" width="' . $barW . '" height="' . $h . '" rx="2" fill="#5c6170" />';
                }
                if ($hDegraded > 0) {
                    $h       = max(2.0, round($hDegraded, 1));
                    $cursorY = round($cursorY - $h, 1);
                    $svg    .= '<rect x="' . $x . '" y="' . $cursorY . '" width="' . $barW . '" height="' . $h . '" rx="2" fill="#c5c8d4" />';
                }
            }
            $svg .= '<text x="' . round($cx, 1) . '" y="' . ($height - 6) . '" text-anchor="middle" fill="#8b91a0" font-size="11">'
                . esc_html($item['short'])
                . '</text></g>';
        }

        $svg .= '</svg></div>';
        return $svg;
    }

    private function textField(
        string $key,
        string $label,
        string $value,
        string $placeholder,
        bool $fullWidth = false
    ): void {
        $name     = Options::OPTION_KEY . '[' . $key . ']';
        $id       = 'wy-f-' . $key;
        $lock     = Options::getOverridingConstant($key);
        $cls      = $fullWidth ? 'wy-field wy-field-full' : 'wy-field';
        $disabled = $lock !== null ? ' disabled="disabled"' : '';
        echo '<div class="' . esc_attr($cls) . '">'
            . '<label for="' . esc_attr($id) . '">' . esc_html($label) . $this->lockBadge($lock) . '</label>'
            . '<input id="' . esc_attr($id) . '" type="text" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" placeholder="' . esc_attr($placeholder) . '"' . $disabled . ' />'
            . '</div>';
    }

    private function toggleRow(
        string $key,
        string $label,
        string $desc,
        bool $checked,
        bool $compact = false
    ): void {
        $name     = Options::OPTION_KEY . '[' . $key . ']';
        $id       = 'wy-sw-' . $key;
        $lock     = Options::getOverridingConstant($key);
        $cls      = $compact ? 'wy-toggle-row wy-toggle-row-compact' : 'wy-toggle-row';
        $disabled = $lock !== null ? ' disabled="disabled"' : '';
        echo '<div class="' . esc_attr($cls . ($lock !== null ? ' is-locked' : '')) . '">'
            . '<div class="wy-toggle-text">'
            . '<label class="wy-toggle-label" for="' . esc_attr($id) . '">' . esc_html($label) . $this->lockBadge($lock) . '</label>';
        if ($desc !== '') {
            echo '<span class="wy-toggle-desc">' . esc_html($desc) . '</span>';
        }
        echo '</div>'
            . '<label class="wy-switch" for="' . esc_attr($id) . '">'
            . ($lock === null ? '<input type="hidden" name="' . esc_attr($name) . '" value="0" />' : '')
            . '<input id="' . esc_attr($id) . '" class="wy-switch-input" type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked($checked, true, false) . $disabled . ' />'
            . '<span class="wy-switch-track" aria-hidden="true"></span>'
            . '</label>'
            . '</div>';
    }

    private function lockBadge(?string $constName): string
    {
        if ($constName === null) {
            return '';
        }

        return ' <span class="wy-lock-badge" title="' . esc_attr($constName) . '">'
            . esc_html__('由 wp-config.php 常量锁定', 'wordyeah-captcha')
            . '</span>';
    }

    private function summaryItem(string $label, string $displayValue, string $sub, bool $isEmpty = false): string
    {
        $valCls = $isEmpty ? 'wy-summary-val is-empty' : 'wy-summary-val';
        return '<div class="wy-summary-item">'
            . '<span class="wy-summary-label">' . esc_html($label) . '</span>'
            . '<span class="' . esc_attr($valCls) . '">' . esc_html($displayValue) . '</span>'
            . '<span class="wy-summary-sub">' . esc_html($sub) . '</span>'
            . '</div>';
    }

    private function chevronSvg(): string
    {
        return '<svg class="wy-fold-chevron" viewBox="0 0 16 16" fill="none" aria-hidden="true">'
            . '<path d="M6 4l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>'
            . '</svg>';
    }
}

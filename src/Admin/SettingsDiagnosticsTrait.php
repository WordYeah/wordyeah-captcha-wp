<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Admin;

use WordYeah\Captcha\Options;

/**
 * Diagnostics tab rendering, 7-day SVG chart, and reusable form field helpers for SettingsPage.
 */
trait SettingsDiagnosticsTrait
{
    private function renderDiagnosticsTab(): void
    {
        $stats = $this->options->getStats7d();
        $nonce = wp_create_nonce(self::NONCE_ACTION);
        $ajax  = admin_url('admin-ajax.php');

        $t        = $stats['totals'];
        $verified = (int) ($t['verified'] ?? 0);
        $blocked  = (int) ($t['rejected'] ?? 0) + (int) ($t['honeypot_blocked'] ?? 0) + (int) ($t['timing_blocked'] ?? 0);
        $degraded = (int) ($t['degraded'] ?? 0);
        $total    = $verified + $blocked + $degraded;

        echo '<div class="wy-summary-strip" aria-label="近 7 天核心统计">';
        echo $this->summaryItem('总核验', $total, '近 7 天累计');
        echo $this->summaryItem('已通过', $verified, $total > 0 ? sprintf('通过率 %.1f%%', ($verified / $total) * 100) : '暂无记录');
        echo $this->summaryItem('已拦截', $blocked, '含蜜罐与极速拦截');
        echo $this->summaryItem('超时降级', $degraded, '上游不可达回退');
        echo '</div>';

        echo '<div class="wy-card">';
        echo '<div class="wy-section-head">'
            . '<h2 class="wy-section-title">接口连通检测</h2>'
            . '<button type="button" class="wy-btn wy-btn-secondary" id="wy-run-check">测试接口连通</button>'
            . '</div>';
        echo '<p class="wy-section-note">实时探测当前模式下的签发与校验接口，不在浏览器中暴露密钥</p>';
        echo '<div id="wy-check-output" class="wy-check-output" aria-live="polite"></div>';
        echo '</div>';

        echo '<div class="wy-card">';
        echo '<div class="wy-section-head">'
            . '<h2 class="wy-section-title">近 7 天验证趋势</h2>'
            . '<button type="button" class="wy-btn wy-btn-ghost" id="wy-reset-stats">清空计数</button>'
            . '</div>';

        if (!$stats['has_data']) {
            echo '<p class="wy-empty">近 7 天暂无校验记录，受保护表单收到提交后将按日自动统计。</p>';
        } else {
            echo $this->renderStatsSvg($stats['days']);
            echo '<div class="wy-table-wrap"><table class="wy-stat-table"><thead><tr>'
                . '<th>日期</th><th>总核验</th><th>已通过</th><th>已拦截</th><th>超时降级</th>'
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

        echo '<script>(function(){'
            . 'var ajaxUrl=' . wp_json_encode($ajax) . ',nonce=' . wp_json_encode($nonce) . ';'
            . 'var btn=document.getElementById("wy-run-check"),out=document.getElementById("wy-check-output");'
            . 'if(btn){btn.addEventListener("click",function(){btn.disabled=true;out.textContent="检测中...";'
            . 'var fd=new FormData();fd.append("action",' . wp_json_encode(self::AJAX_TEST_ACTION) . ');fd.append("nonce",nonce);'
            . 'fetch(ajaxUrl,{method:"POST",body:fd,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(d){'
            . 'btn.disabled=false;if(!d||!d.success){out.textContent="检测失败";return;}'
            . 'out.textContent="";var frag=document.createDocumentFragment();'
            . '(d.data&&Array.isArray(d.data.checks)?d.data.checks:[]).forEach(function(c){'
            . 'var row=document.createElement("div");row.className="wy-check-row "+(c&&c.ok?"is-ok":"is-err");'
            . 'var nameEl=document.createElement("span");nameEl.className="wy-check-name";nameEl.textContent=c&&c.name!=null?String(c.name):"";'
            . 'var msgEl=document.createElement("span");msgEl.textContent=c&&c.message!=null?String(c.message):"";'
            . 'row.appendChild(nameEl);row.appendChild(msgEl);frag.appendChild(row);'
            . '});out.appendChild(frag);'
            . '}).catch(function(){btn.disabled=false;out.textContent="请求异常";});});}'
            . 'var rst=document.getElementById("wy-reset-stats");'
            . 'if(rst){rst.addEventListener("click",function(){var fd=new FormData();fd.append("action",' . wp_json_encode(self::AJAX_RESET_STATS) . ');fd.append("nonce",nonce);'
            . 'fetch(ajaxUrl,{method:"POST",body:fd,credentials:"same-origin"}).then(function(){window.location.reload();});});}'
            . '})();</script>';
    }

    /**
     * Render a minimal native SVG 7-day stacked bar chart.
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
            . '<span class="wy-legend-item"><span class="wy-legend-dot" style="background:#3858e9"></span>已通过</span>'
            . '<span class="wy-legend-item"><span class="wy-legend-dot" style="background:#5c6170"></span>已拦截</span>'
            . '<span class="wy-legend-item"><span class="wy-legend-dot" style="background:#c5c8d4"></span>超时降级</span>'
            . '</div>'
            . '<svg class="wy-chart-svg" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="近 7 天验证统计柱状图">';

        // Subtle horizontal baseline & midpoint gridline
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
                '%s：总核验 %d（通过 %d，拦截 %d，降级 %d）',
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
        $name = Options::OPTION_KEY . '[' . $key . ']';
        $id   = 'wy-f-' . $key;
        $cls  = $fullWidth ? 'wy-field wy-field-full' : 'wy-field';
        echo '<div class="' . esc_attr($cls) . '">'
            . '<label for="' . esc_attr($id) . '">' . esc_html($label) . '</label>'
            . '<input id="' . esc_attr($id) . '" type="text" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" placeholder="' . esc_attr($placeholder) . '" />'
            . '</div>';
    }

    private function toggleRow(
        string $key,
        string $label,
        string $desc,
        bool $checked,
        bool $compact = false
    ): void {
        $name = Options::OPTION_KEY . '[' . $key . ']';
        $id   = 'wy-sw-' . $key;
        $cls  = $compact ? 'wy-toggle-row wy-toggle-row-compact' : 'wy-toggle-row';
        echo '<div class="' . esc_attr($cls) . '">'
            . '<div class="wy-toggle-text">'
            . '<label class="wy-toggle-label" for="' . esc_attr($id) . '">' . esc_html($label) . '</label>';
        if ($desc !== '') {
            echo '<span class="wy-toggle-desc">' . esc_html($desc) . '</span>';
        }
        echo '</div>'
            . '<label class="wy-switch" for="' . esc_attr($id) . '">'
            . '<input type="hidden" name="' . esc_attr($name) . '" value="0" />'
            . '<input id="' . esc_attr($id) . '" class="wy-switch-input" type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked($checked, true, false) . ' />'
            . '<span class="wy-switch-track" aria-hidden="true"></span>'
            . '</label>'
            . '</div>';
    }

    private function summaryItem(string $label, int $count, string $sub): string
    {
        return '<div class="wy-summary-item">'
            . '<span class="wy-summary-label">' . esc_html($label) . '</span>'
            . '<span class="wy-summary-val">' . $count . '</span>'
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

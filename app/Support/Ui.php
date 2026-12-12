<?php

namespace App\Support;

use App\Pilot\Settings;

/**
 * Which interface a person sees: Studio (the new one) or Classic, which Studio style, and how much motion.
 * Each person chooses in Settings → Appearance; "Follow the company" uses the Director's default (also used by the sign-in screen).
 */
class Ui
{
    public const STYLES = [
        'clean' => ['label' => 'Clean Pro', 'theme' => 'light', 'desc' => 'White and soft grey with a deep blue accent. Crisp and businesslike.', 'swatch' => ['#F6F7F9', '#FFFFFF', '#1F5AE0', '#0F172A']],
        'graphite' => ['label' => 'Graphite', 'theme' => 'dark', 'desc' => 'Neutral charcoal with a green accent. Easy on the eyes for long days.', 'swatch' => ['#0E0F11', '#16181B', '#2ECC71', '#F2F3F5']],
        'green' => ['label' => 'Unicrop Green', 'theme' => 'light', 'desc' => 'Your agro green on a light, professional base.', 'swatch' => ['#F4F7F4', '#FFFFFF', '#1E7B45', '#13261A']],
        'kommo' => ['label' => 'Kommo CRM', 'theme' => 'light', 'desc' => 'Navy menu bar, cool grey canvas and bright CRM blue. Dense, made for pipelines.', 'swatch' => ['#EEF2F5', '#0F2A43', '#3D8AF7', '#1D2733']],
        'midnight' => ['label' => 'Midnight Blue', 'theme' => 'dark', 'desc' => 'Deep navy with a calm blue accent. Corporate and focused.', 'swatch' => ['#0B1424', '#101C30', '#4C8DFF', '#EAF1FB']],
    ];

    private static ?array $cache = null;

    public static function companyUi(): string
    {
        return Settings::get('ui_default', 'studio') === 'classic' ? 'classic' : 'studio';
    }

    public static function companyStyle(): string
    {
        $s = (string) Settings::get('ui_style', 'clean');

        return isset(self::STYLES[$s]) ? $s : 'clean';
    }

    /** ['ui' => studio|classic, 'style' => key, 'theme' => light|dark, 'motion' => full|calm|off] for the signed-in person. */
    public static function current(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $p = auth()->check() ? auth()->user()->prefs() : [];
        $ui = ($p['ui'] ?? 'auto') === 'auto' ? self::companyUi() : $p['ui'];
        $style = ($p['style'] ?? 'auto') === 'auto' || ! isset(self::STYLES[$p['style'] ?? '']) ? self::companyStyle() : $p['style'];

        return self::$cache = ['ui' => $ui === 'classic' ? 'classic' : 'studio', 'style' => $style, 'theme' => self::STYLES[$style]['theme'], 'motion' => $p['motion'] ?? 'full'];
    }

    public static function studio(): bool
    {
        return self::current()['ui'] === 'studio';
    }

    public static function forget(): void
    {
        self::$cache = null;
    }
}

<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
 * Lead description formatter.
 *
 * Importers (Meta lead ads, Lead Sync, web forms) write the description as one
 * "Label: value" pair per line, e.g.
 *
 *   Where are you currently based?: elsewhere in india
 *   Form: EBV Ultra Luxury Villas - HNI/NRI Qualified - Dec 2026
 *   Meta lead ID: 3648881571959310
 *
 * This splits those lines into form questions + answers, other fields, and
 * where-the-lead-came-from details, so the pop-up can show them as Q&A cards.
 * Anything that does not look like a pair stays as plain text.
 */

/** Labels that describe the lead's origin rather than the lead itself. */
function ccx_leads_description_source_keys()
{
    return [
        'form', 'form name', 'form id', 'campaign', 'campaign name', 'campaign id',
        'ad', 'ad name', 'ad id', 'ad set', 'adset', 'ad set name', 'adset name',
        'meta lead id', 'lead id', 'facebook lead id', 'platform', 'page', 'page name',
        'source', 'lead source', 'utm source', 'utm medium', 'utm campaign', 'utm term',
        'utm content', 'gclid', 'fbclid', 'referrer', 'landing page', 'website', 'url',
        'submitted at', 'submitted on', 'created time', 'sheet', 'sheet row',
    ];
}

function ccx_leads_description_is_question($label)
{
    if (substr($label, -1) === '?') {
        return true;
    }

    return (bool) preg_match('/^(what|when|where|which|who|whom|whose|why|how|does|do|did|is|are|was|were|will|would|can|could|should|have|has|may)\b/i', $label);
}

/**
 * @return array ['qa' => [[q, a]], 'fields' => [[label, value]], 'source' => [[label, value]], 'notes' => [line]]
 */
function ccx_leads_parse_description($html)
{
    // Stored either as plain text or as nl2br(html_escape(text)): normalise to plain lines.
    $text = preg_replace('/<br\s*\/?>/i', "\n", (string) $html);
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    $out    = ['qa' => [], 'fields' => [], 'source' => [], 'notes' => []];
    $source = ccx_leads_description_source_keys();

    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }

        // "Label: value" — split on the first colon followed by a space, so
        // times (10:30) and URLs (https://) inside values are left alone.
        if (!preg_match('/^(.{1,200}?):\s+(.+)$/u', $line, $m) || preg_match('#^[a-z]+://#i', $m[1])) {
            $out['notes'][] = $line;
            continue;
        }

        $label = trim($m[1]);
        $value = trim($m[2]);
        $key   = strtolower(trim(preg_replace('/[^a-z0-9]+/i', ' ', $label)));

        if (in_array($key, $source, true)) {
            $out['source'][] = [$label, $value];
        } elseif (ccx_leads_description_is_question($label)) {
            $out['qa'][] = [$label, $value];
        } else {
            $out['fields'][] = [$label, $value];
        }
    }

    return $out;
}

/** Answers from form fields often arrive all lower-case ("just exploring"). */
function ccx_leads_description_tidy($value)
{
    if ($value !== '' && $value === mb_strtolower($value) && !preg_match('#[@/]|^\+?\d#', $value)) {
        return mb_strtoupper(mb_substr($value, 0, 1)) . mb_substr($value, 1);
    }

    return $value;
}

/** HTML for the lead pop-up's Description block. */
function ccx_leads_render_description($html)
{
    if (trim(strip_tags((string) $html)) === '') {
        return '-';
    }

    $d = ccx_leads_parse_description($html);

    // Nothing structured: keep the original rendering exactly.
    if (!$d['qa'] && !$d['fields'] && !$d['source']) {
        return process_text_content_for_display($html);
    }

    $link = function ($v) {
        return function_exists('check_for_links') ? check_for_links(e($v)) : e($v);
    };

    $o = '<div class="ccx-desc">';

    if ($d['qa']) {
        $o .= '<div class="ccx-desc-qa">';
        foreach ($d['qa'] as $i => $qa) {
            $o .= '<div class="ccx-qa">'
                . '<div class="ccx-qa-q"><span class="ccx-qa-n">Q' . ($i + 1) . '</span>' . e($qa[0]) . '</div>'
                . '<div class="ccx-qa-a">' . $link(ccx_leads_description_tidy($qa[1])) . '</div>'
                . '</div>';
        }
        $o .= '</div>';
    }

    if ($d['fields']) {
        $o .= '<dl class="ccx-desc-fields">';
        foreach ($d['fields'] as $f) {
            $o .= '<div><dt>' . e($f[0]) . '</dt><dd>' . $link($f[1]) . '</dd></div>';
        }
        $o .= '</dl>';
    }

    if ($d['notes']) {
        $o .= '<div class="ccx-desc-notes">';
        foreach ($d['notes'] as $n) {
            $o .= '<p>' . $link($n) . '</p>';
        }
        $o .= '</div>';
    }

    if ($d['source']) {
        $o .= '<div class="ccx-desc-source"><span class="ccx-desc-source-h"><i class="fa-solid fa-bullhorn"></i> Source</span>';
        foreach ($d['source'] as $s) {
            $o .= '<span class="ccx-desc-chip"><b>' . e($s[0]) . '</b> ' . $link($s[1]) . '</span>';
        }
        $o .= '</div>';
    }

    return $o . '</div>';
}

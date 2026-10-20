<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Local plugin "staticpage" - View page
 *
 * Enhanced version with database storage, OG tags, and SEO support.
 *
 * @package    local_staticpage
 * @copyright  2013 Alexander Bias, Ulm University <alexander.bias@uni-ulm.de>
 * @copyright  2025 PreparaOposiciones - Enhanced version
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Include config.php.
// phpcs:disable moodle.Files.RequireLogin.Missing
require(__DIR__ . '/../../config.php');

// Globals.
global $CFG, $PAGE, $USER, $FULLME, $DB, $SITE;

// Include lib.php.
require_once($CFG->dirroot . '/local/staticpage/lib.php');

// Get plugin config.
$localstaticpageconfig = get_config('local_staticpage');

// Require login if configured.
if (
    $localstaticpageconfig->forcelogin == STATICPAGE_FORCELOGIN_YES ||
        ($localstaticpageconfig->forcelogin == STATICPAGE_FORCELOGIN_GLOBAL && $CFG->forcelogin)
) {
    require_login();
}

// View only with /static/ URL when Apache rewrite is enabled.
if ($localstaticpageconfig->apacherewrite == true) {
    if (strpos($FULLME, '/static/') === false) {
        die;
    }
}

// Get requested page's slug/name.
$pageslug = required_param('page', PARAM_ALPHANUMEXT);

// Public canonical routes. Apache internally rewrites these paths to this
// controller, while direct legacy requests must consolidate with a 301.
$cleanurls = [
    'preparar-oposiciones-online' => '/preparar-oposiciones-online/',
    'academia-oposiciones-online' => '/academia-oposiciones-online/',
    'como-preparar-oposiciones' => '/como-preparar-oposiciones/',
    'contacto' => '/legal/contacto',
    'faq' => '/legal/faq',
    'terminos' => '/legal/terminos',
    'privacidad' => '/legal/privacidad',
    'cookies' => '/legal/cookies',
];

$requestpath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (isset($cleanurls[$pageslug]) && $requestpath === '/local/staticpage/view.php') {
    header('Location: ' . $CFG->wwwroot . $cleanurls[$pageslug], true, 301);
    exit;
}

// Fetch context.
$context = \context_system::instance();

// Set context before any format_* call: format_string() reads $PAGE->context
// and otherwise emits a warning on anonymous visits. Keep this here so adding
// more formatting above the page setup below cannot reopen that bug.
$PAGE->set_context($context);

// Initialize page data variables.
$pagedata = null;
$pagecontent = '';
$pagetitle = '';
$metadescription = '';
$ogimage = '';
$source = 'file'; // Track where content comes from.

// PRIORITY 1: Try to fetch from database (new storage).
if ($DB->get_manager()->table_exists('local_staticpage_pages')) {
    $pagedata = $DB->get_record('local_staticpage_pages', [
        'slug' => $pageslug,
        'status' => 1, // Only published pages.
    ]);
}

if ($pagedata) {
    // Content from database.
    $source = 'database';
    $pagetitle = format_string($pagedata->title);
    $pagecontent = $pagedata->content;
    $metadescription = $pagedata->metadescription ?? '';
    $ogimage = $pagedata->ogimage ?? '';
    $contentformat = $pagedata->contentformat;

    // R23: recover per-page <style> for DB-stored pages.
    // setup_static_pages.php stores the whole .html document (including
    // <head><style>) verbatim in the `content` column. The format_text() call
    // further down runs with noclean=false, so HTMLPurifier strips <head>/<style>
    // and every page's custom CSS was silently lost — which is why marketing
    // static pages (como-funciona, convocatorias, recursos…) rendered unstyled.
    // The file branch below already rescues styles (see the "Extract and preserve
    // style tags" block); this mirrors that for the DB branch: lift <style> into
    // additionalhtmlhead and reduce $pagecontent to the document body. Content is
    // admin-curated (same trust level as the file branch), and only CSS text is
    // re-emitted (no arbitrary head HTML), with a defensive strip of any stray
    // </style>/<script> sequence.
    if (stripos($pagecontent, '<style') !== false || stripos($pagecontent, '<body') !== false) {
        $dbdoc = new DOMDocument();
        @$dbdoc->loadHTML('<?xml encoding="UTF-8">' . $pagecontent);

        // Collect and remove all <style> blocks (more robust than the file
        // branch, which only lifted the first).
        $stylenodes = [];
        foreach ($dbdoc->getElementsByTagName('style') as $stylenode) {
            $stylenodes[] = $stylenode;
        }
        $collectedcss = '';
        foreach ($stylenodes as $stylenode) {
            $css = (string)$stylenode->nodeValue;
            if (trim($css) !== '') {
                // nodeValue is already parsed CSS (no live tags), but strip any
                // stray closing/opening tag sequence as defense in depth.
                $css = preg_replace('#</\s*style#i', '', $css);
                $css = preg_replace('#<\s*script#i', '', $css);
                $collectedcss .= $css . "\n";
            }
            if ($stylenode->parentNode !== null) {
                $stylenode->parentNode->removeChild($stylenode);
            }
        }
        if (trim($collectedcss) !== '') {
            $CFG->additionalhtmlhead = ($CFG->additionalhtmlhead ?? '') . '<style>' . $collectedcss . '</style>';
        }

        // Reduce content to the <body> so the TOC and format_text operate on the
        // markup only (parity with the file branch's saveHTML($body)).
        $dbbody = $dbdoc->getElementsByTagName('body')->item(0);
        if ($dbbody !== null) {
            $pagecontent = $dbdoc->saveHTML($dbbody);
        }
    }
} else {
    // FALLBACK: Try to fetch from filearea (legacy storage).
    $filename = "$pageslug.html";
    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'local_staticpage', 'documents', 0, '/', $filename);

    if (!$file) {
        throw new \moodle_exception('pagenotfound', 'local_staticpage');
    }

    // Get file content and parse HTML.
    $filecontents = $file->get_content();
    $staticdoc = new DOMDocument();
    @$staticdoc->loadHTML('<?xml encoding="UTF-8">' . $filecontents);

    // Extract title from h1 or title tag.
    if (!empty($staticdoc->getElementsByTagName('h1')->item(0)->nodeValue)) {
        $firsth1 = format_string($staticdoc->getElementsByTagName('h1')->item(0)->nodeValue);
    } else {
        $firsth1 = $pageslug;
    }

    if (!empty($staticdoc->getElementsByTagName('title')->item(0)->nodeValue)) {
        $doctitle = format_string($staticdoc->getElementsByTagName('title')->item(0)->nodeValue);
    } else {
        $doctitle = $pageslug;
    }

    // Set title based on config.
    if ($localstaticpageconfig->documenttitlesource == STATICPAGE_TITLE_H1) {
        $pagetitle = $firsth1;
    } else {
        $pagetitle = $doctitle;
    }

    // Extract meta description from HTML if present.
    $metanodes = $staticdoc->getElementsByTagName('meta');
    foreach ($metanodes as $metanode) {
        if ($metanode->getAttribute('name') === 'description') {
            $metadescription = $metanode->getAttribute('content');
            break;
        }
    }

    // Extract body content.
    $body = $staticdoc->getElementsByTagName('body')->item(0);
    if ($body) {
        $pagecontent = $staticdoc->saveHTML($body);
    }

    // Extract and preserve style tags.
    if (!empty($staticdoc->getElementsByTagName('style')->item(0)->nodeValue)) {
        $style = $staticdoc->getElementsByTagName('style')->item(0)->nodeValue;
        $CFG->additionalhtmlhead = $CFG->additionalhtmlhead . '<style>' . $style . '</style>';
    }

    // Extract and preserve link tags.
    if (!empty($staticdoc->getElementsByTagName('link'))) {
        $linknodes = $staticdoc->getElementsByTagName('link');
        foreach ($linknodes as $linknode) {
            $CFG->additionalhtmlhead .= $staticdoc->saveHTML($linknode);
        }
    }

    $contentformat = FORMAT_HTML;
}

// Build the page URL.
if ($localstaticpageconfig->apacherewrite == true) {
    $pageurl = new moodle_url('/static/' . $pageslug . '.html');
} else {
    $pageurl = new moodle_url('/local/staticpage/view.php', ['page' => $pageslug]);
}

// Set page URL.
$PAGE->set_url($pageurl);

// Legal documents use the standard theme shell. Reusing frontpage injects the
// retired homepage slider/about sections above their content.
$islegal = in_array($pageslug, ['terminos', 'privacidad'], true);
$PAGE->set_pagelayout($islegal ? 'base' : 'frontpage');

// Marketing/landing pages render as a full-bleed, self-styled landing (their
// content is a designed page, not an article). They drop the "article chrome"
// (page heading, breadcrumbs, reading time, TOC, share, prev/next) that legal
// and reference pages keep. Add a slug here to opt a page into the landing look.
$marketingslugs = ['como-funciona'];
$hidechrome = in_array($pageslug, $marketingslugs, true);
// Legal documents provide their own title and editorial update date. Keep the
// article and its index, without the duplicate theme heading or blog controls.

// Add special body classes for static pages.
$PAGE->add_body_class('local-staticpage');
$PAGE->add_body_class('local-staticpage-' . $pageslug);
$PAGE->add_body_class('staticpage-transparent-nav'); // Custom class for navbar styling.
if ($islegal) {
    $PAGE->add_body_class('staticpage-legal');
    $CFG->additionalhtmlhead = ($CFG->additionalhtmlhead ?? '') . '<style>
body.staticpage-legal #page-header{display:none}
body.staticpage-legal #region-main>div{background:transparent!important;box-shadow:none!important;padding:0!important}
body.staticpage-legal .staticpage-content-wrapper{padding:1rem 1.5rem 2rem}
body.staticpage-legal .staticpage-breadcrumbs{max-width:900px;margin:0 auto;padding:.5rem 1.5rem}
body.staticpage-legal .legal-index{margin:1.25rem 0;padding:1rem 1.25rem;background:#f5f8fd;border:1px solid #dbe6f3;border-radius:12px}
body.staticpage-legal .legal-index summary{cursor:pointer;color:#1f3a5f;font-weight:600}
body.staticpage-legal .legal-index summary:focus-visible{outline:2px solid #b64b08;outline-offset:4px}
body.staticpage-legal .legal-index .toc-title{display:none}
body.staticpage-legal .legal-index ul{margin:.75rem 0 0}
body.staticpage-legal #page-content .legal-content h1{font-size:clamp(1.8rem,4vw,2.45rem);line-height:1.2}
@media(max-width:600px){
body.staticpage-legal .staticpage-content-wrapper{padding:1rem 0 2rem}
body.staticpage-legal .staticpage-article{padding:1.25rem}
body.staticpage-legal .staticpage-breadcrumbs{padding:.5rem 0}
body.staticpage-legal .legal-index{padding:.8rem}
}
</style>';
}
if ($hidechrome) {
    $PAGE->add_body_class('staticpage-chromeless');
}

// Set page title and heading.
$PAGE->set_title($pagetitle . ' | ' . $SITE->shortname);
// Landing pages provide their own H1 in the content, so suppress the theme page
// heading to avoid a duplicate/stray heading above the hero.
$PAGE->set_heading(($hidechrome || $islegal) ? '' : $pagetitle);

// ============================================================================
// SEO & OG META TAGS
// ============================================================================

// Canonical URL — use each public clean URL rather than this internal target.
if (isset($cleanurls[$pageslug])) {
    $canonicalurl = $CFG->wwwroot . $cleanurls[$pageslug];
} else {
    $canonicalurl = $pageurl->out(false);
}

// Default OG image (site logo or custom).
if (empty($ogimage)) {
    // Try to get theme logo or use a default.
    $ogimage = $CFG->wwwroot . '/theme/remui/pix/og-default.png';
}

// Build meta tags.
$metatags = [];

// Basic SEO.
if (!empty($metadescription)) {
    $metatags[] = '<meta name="description" content="' . s($metadescription) . '">';
}
$metatags[] = '<link rel="canonical" href="' . s($canonicalurl) . '">';

// Open Graph tags for Facebook, LinkedIn, etc.
$metatags[] = '<meta property="og:type" content="article">';
$metatags[] = '<meta property="og:title" content="' . s($pagetitle) . '">';
$metatags[] = '<meta property="og:url" content="' . s($canonicalurl) . '">';
$metatags[] = '<meta property="og:site_name" content="' . s($SITE->fullname) . '">';
if (!empty($metadescription)) {
    $metatags[] = '<meta property="og:description" content="' . s($metadescription) . '">';
}
$metatags[] = '<meta property="og:image" content="' . s($ogimage) . '">';
$metatags[] = '<meta property="og:locale" content="es_ES">';

// Twitter Card tags.
$metatags[] = '<meta name="twitter:card" content="summary_large_image">';
$metatags[] = '<meta name="twitter:title" content="' . s($pagetitle) . '">';
if (!empty($metadescription)) {
    $metatags[] = '<meta name="twitter:description" content="' . s($metadescription) . '">';
}
$metatags[] = '<meta name="twitter:image" content="' . s($ogimage) . '">';

// Schema.org JSON-LD for rich snippets.
$schemaorg = [
    '@context' => 'https://schema.org',
    '@type' => 'WebPage',
    'name' => $pagetitle,
    'url' => $canonicalurl,
    'publisher' => [
        '@type' => 'Organization',
        'name' => $SITE->fullname,
        'url' => $CFG->wwwroot,
    ],
];
if (!empty($metadescription)) {
    $schemaorg['description'] = $metadescription;
}
if ($pagedata && !empty($pagedata->timemodified)) {
    $schemaorg['dateModified'] = date('c', $pagedata->timemodified);
}
if ($pagedata && !empty($pagedata->timecreated)) {
    $schemaorg['datePublished'] = date('c', $pagedata->timecreated);
}

// SEC2/R14: harden JSON-LD against `</script>` injection inside the data — a
// course or FAQ field that contains the literal close tag would otherwise
// break out of the script block and execute arbitrary HTML/JS. JSON_HEX_*
// flags escape `<`, `>`, `&`, `'`, `"` as `\u00XX`, which schema.org parsers
// still accept but the browser HTML tokenizer cannot exploit.
$metatags[] = '<script type="application/ld+json">' . json_encode($schemaorg,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';

// Add all meta tags to HTML head.
$CFG->additionalhtmlhead = $CFG->additionalhtmlhead . "\n" . implode("\n", $metatags);

// ============================================================================
// OUTPUT PAGE
// ============================================================================

// Use page helper for enhanced features.
use local_staticpage\page_helper;

echo $OUTPUT->header();

// Generate breadcrumbs (article chrome — skipped for landing pages).
if (!$hidechrome) {
    echo page_helper::generate_breadcrumbs($pagetitle, $canonicalurl);
}

// Wrap content in a styled container for static pages.
echo '<div class="staticpage-content-wrapper">';
echo '<article class="staticpage-article">';

// Reading time and page meta (article chrome — skipped for landing pages).
if (!$hidechrome && !$islegal) {
    $readingtime = page_helper::calculate_reading_time($pagecontent);
    echo '<div class="staticpage-meta">';
    echo '<span class="reading-time"><i class="fa fa-clock-o"></i> ' . $readingtime['formatted'] . '</span>';
    echo '</div>';
}

$legalheadingids = [];
// Process content and generate TOC. Landing pages skip both: their markup is
// self-contained and must not be rewritten with anchor ids.
if ($hidechrome) {
    $processedcontent = $pagecontent;
} else {
    $tocresult = page_helper::generate_toc($pagecontent);
    $processedcontent = $tocresult['content'];
    if (!empty($tocresult['toc'])) {
        if ($islegal) {
            preg_match_all('/href="#([^"]+)"/', $tocresult['toc'], $headingmatches);
            $legalheadingids = $headingmatches[1];
            // Place the index below the document's title/date, before clauses.
            // callback keeps replacement text literal (no $ backreferences).
            $inserted = 0;
            $legalindex = '<div class="legal-index">' . $tocresult['toc'] . '</div>';
            $processedcontent = preg_replace_callback(
                '#(<p\b[^>]*class="legal-updated"[^>]*>.*?</p>)#s',
                function($match) use ($legalindex) { return $match[0] . $legalindex; },
                $processedcontent, 1, $inserted
            );
            if (!$inserted) {
                echo $tocresult['toc'];
            }
        } else {
            echo $tocresult['toc'];
        }
    }
}

// Page content.
if ($source === 'database') {
    // R16a: even DB-sourced static pages must run through cleanup. trusted=true
    // + noclean=true was the leftover branch SEC2 missed; if an admin-edited
    // page ever picks up content from a less-privileged source (eg. a paste
    // from a compromised account) the noclean flag would have let stored XSS
    // ride straight to the browser. format_text still applies filters with
    // the safer flags below.
    //
    // R22c: cache the rendered output. format_text runs the full filter chain
    // (multilang, autolink, format_string, etc.) — expensive when fired on
    // every legal pageview. Key by slug + format + contextid + page mtime so
    // any admin save invalidates implicitly. 24h TTL bounds staleness even if
    // mtime tracking misses an edge case.
    $renderedcache = \cache::make('local_staticpage', 'rendered_html');
    $cachekey = $pageslug . ':' . $contentformat . ':' . $context->id . ':' . (int)($pagedata->timemodified ?? 0);
    if ($islegal) {
        $cachekey .= ':legal-layout-v2';
    }
    $rendered = $renderedcache->get($cachekey);
    if ($rendered === false) {
        $rendered = format_text($processedcontent, $contentformat, [
            'trusted' => false,
            'noclean' => false,
            'filter' => true,
            'context' => $context,
        ]);
        $renderedcache->set($cachekey, $rendered);
    }
    if ($islegal) {
        // Cleanup strips heading IDs. Restore only the IDs generated by our
        // helper for this document, without changing clause text or links.
        $headingindex = 0;
        $rendered = preg_replace_callback('#<h[23]\b[^>]*>#i',
            function($match) use ($legalheadingids, &$headingindex) {
                $id = $legalheadingids[$headingindex++] ?? null;
                if ($id === null) { return $match[0]; }
                return substr($match[0], 0, -1) . ' id="' . s($id) . '">';
            }, $rendered);
        // Moodle's sanitizer strips details/summary. Wrap only the already
        // sanitized generated index afterwards; document HTML stays sanitized.
        $rendered = preg_replace_callback('#<div class="legal-index">(.*?)</div>#s',
            function($match) {
                return '<details class="legal-index"><summary>' .
                    s(get_string('tableofcontents', 'local_staticpage')) . '</summary>' .
                    $match[1] . '</details>';
            }, $rendered);
    }
    echo $rendered;
} else {
    // File content - respect plugin settings.
    if (
        $localstaticpageconfig->processfilters == STATICPAGE_PROCESSFILTERS_YES &&
            $localstaticpageconfig->cleanhtml == STATICPAGE_CLEANHTML_YES
    ) {
        echo format_text($processedcontent, FORMAT_HTML, ['trusted' => false, 'noclean' => false, 'filter' => true]);
    } else if (
        $localstaticpageconfig->processfilters == STATICPAGE_PROCESSFILTERS_YES &&
            $localstaticpageconfig->cleanhtml == STATICPAGE_CLEANHTML_NO
    ) {
        // SEC2: even when the admin chose cleanhtml=NO, never pass trusted=true +
        // noclean=true. format_text with those flags hands raw HTML straight to
        // the browser; combined with externally-sourced content this is a
        // ready-made XSS vector. Keep cleanup on regardless of the toggle.
        echo format_text($processedcontent, FORMAT_HTML, ['trusted' => false, 'noclean' => false, 'filter' => true]);
    } else if (
        $localstaticpageconfig->processfilters == STATICPAGE_PROCESSFILTERS_NO &&
            $localstaticpageconfig->cleanhtml == STATICPAGE_CLEANHTML_YES
    ) {
        echo format_text($processedcontent, FORMAT_HTML, ['trusted' => false, 'noclean' => false, 'filter' => false]);
    } else if (
        $localstaticpageconfig->processfilters == STATICPAGE_PROCESSFILTERS_NO &&
            $localstaticpageconfig->cleanhtml == STATICPAGE_CLEANHTML_NO
    ) {
        // SEC2: same rationale.
        echo format_text($processedcontent, FORMAT_HTML, ['trusted' => false, 'noclean' => false, 'filter' => false]);
    } else {
        echo $processedcontent;
    }
}

// Last modified date (for database pages) — article chrome, skipped on landings.
if ($pagedata && !empty($pagedata->timemodified) && !$hidechrome && !$islegal) {
    echo page_helper::format_last_modified($pagedata->timemodified);
}

// Social sharing buttons (article chrome — skipped for landing pages).
if (!$hidechrome && !$islegal) {
    echo page_helper::generate_share_buttons($canonicalurl, $pagetitle, $metadescription);
}

// Previous/Next navigation (for database pages) — skipped on landings.
if ($source === 'database' && !$hidechrome && !$islegal) {
    $pagenav = page_helper::get_page_navigation($pageslug);
    if ($pagenav['prev'] || $pagenav['next']) {
        echo '<nav class="staticpage-pagination">';
        if ($pagenav['prev']) {
            $prevurl = new moodle_url('/local/staticpage/view.php', ['page' => $pagenav['prev']->slug]);
            echo '<a href="' . $prevurl . '" class="pagination-prev">';
            echo '<i class="fa fa-arrow-left"></i> ' . get_string('previouspage', 'local_staticpage');
            echo '<span class="pagination-title">' . s($pagenav['prev']->title) . '</span>';
            echo '</a>';
        } else {
            echo '<span class="pagination-prev disabled"></span>';
        }
        if ($pagenav['next']) {
            $nexturl = new moodle_url('/local/staticpage/view.php', ['page' => $pagenav['next']->slug]);
            echo '<a href="' . $nexturl . '" class="pagination-next">';
            echo get_string('nextpage', 'local_staticpage') . ' <i class="fa fa-arrow-right"></i>';
            echo '<span class="pagination-title">' . s($pagenav['next']->title) . '</span>';
            echo '</a>';
        } else {
            echo '<span class="pagination-next disabled"></span>';
        }
        echo '</nav>';
    }
}

echo '</article>';
echo '</div>';

// Log this view.
$logevent = \local_staticpage\event\staticpage_viewed::create([
    'userid' => $USER->id,
    'context' => $context,
    'other' => [
        'title' => $pagetitle,
        'page' => $pageslug,
        'source' => $source,
    ],
]);
$logevent->trigger();

echo $OUTPUT->footer();

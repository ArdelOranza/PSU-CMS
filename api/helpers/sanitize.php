<?php
// DOMDocument allowlist HTML sanitizer for rich-text content fields.

function clean_html(string $html, bool $allowDataImages = false): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }

    $allowedTags = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'a', 'blockquote', 'h1', 'h2', 'h3'];
    if ($allowDataImages) {
        $allowedTags[] = 'img';
    }
    $dropSubtreeTags = ['script', 'style', 'iframe', 'object', 'embed', 'template', 'svg', 'math', 'noscript', 'form', 'textarea'];
    $voidTags = ['br', 'img'];

    $dom = new DOMDocument('1.0', 'UTF-8');
    $prevErrors = libxml_use_internal_errors(true);
    try {
        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="psu-sanitize-root">'
            . $html
            . '</div></body></html>';
        $dom->loadHTML($wrapped, LIBXML_NONET);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);
    }

    $xpath = new DOMXPath($dom);
    $root = $xpath->query('//*[@id="psu-sanitize-root"]')->item(0);
    if (!$root) {
        return '';
    }

    $serialize = null;
    $serialize = function (DOMNode $node) use (&$serialize, $allowedTags, $dropSubtreeTags, $voidTags, $allowDataImages): string {
        if ($node->nodeType === XML_TEXT_NODE) {
            return htmlspecialchars($node->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return '';
        }

        $tag = strtolower($node->nodeName);
        if (in_array($tag, $dropSubtreeTags, true)) {
            return '';
        }

        $inner = '';
        foreach ($node->childNodes as $child) {
            $inner .= $serialize($child);
        }

        if (!in_array($tag, $allowedTags, true)) {
            return $inner;
        }

        if ($tag === 'img') {
            if (!$allowDataImages) {
                return '';
            }
            $src = trim((string) $node->getAttribute('src'));
            if (!preg_match('#^data:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=]+$#i', $src)) {
                return '';
            }
            return '<img src="' . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        }

        if ($tag === 'a') {
            $href = trim((string) $node->getAttribute('href'));
            if ($href !== '' && preg_match('#^(https?://[^\s<>"\']+|mailto:[^\s<>"\']+)$#i', $href)) {
                return '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . '" target="_blank" rel="noopener noreferrer">' . $inner . '</a>';
            }
            return '<a>' . $inner . '</a>';
        }

        if (in_array($tag, $voidTags, true)) {
            return "<$tag>";
        }

        return "<$tag>$inner</$tag>";
    };

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $serialize($child);
    }

    return trim($out);
}

// News and announcement content may contain pasted base64 raster images.
function clean_news_html(string $html): string
{
    return clean_html($html, true);
}

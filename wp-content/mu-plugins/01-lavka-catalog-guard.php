<?php
/**
 * Plugin Name: Lavka catalogue action guard
 * Description: Retire legacy catalogue add links before Woo starts a session or builds a catalogue.
 * Version: 1.0.0
 */

defined('ABSPATH') || exit;

/** A cleaned local destination, never the incoming host, query or a decoded path. */
function lavka_retired_catalog_add(string $method, string $uri, array $query): ?string {
    if (!isset($query['add-to-cart']) || !in_array($method, ['GET', 'HEAD'], true)) return null;
    $path = explode('?', $uri, 2)[0];
    // The home page also hosts the shop. Keep intentional /?add-to-cart=... campaign links.
    if ($path === '/' && array_intersect_key($query, array_flip(['pp', 'per_page', 'product_cat', 'psu_filters', 'catalog_search']))) {
        return '/';
    }
    if (!preg_match('~^/(?:index\.php/)?(?:category|brand|p)/~i', $path)) return null;
    if (strlen($path) > 2048 || !preg_match('~^/[a-zA-Z0-9_/%.-]+$~D', $path)
        || preg_match('~%2f|%5c|%2e|%0[ad]|%(?![0-9a-f]{2})|/\.\.?(?:/|$)~i', $path)) return '/';
    return $path;
}

// This must run at MU load. wp_loaded is too late to save the Woo session/bootstrap cost.
if (isset($_GET['add-to-cart']) && !(defined('WP_CLI') && WP_CLI) && !wp_doing_cron()) {
    $lavka_destination = lavka_retired_catalog_add($_SERVER['REQUEST_METHOD'] ?? '', $_SERVER['REQUEST_URI'] ?? '', $_GET);
    if ($lavka_destination !== null) {
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex');
        header('Vary: Sec-Fetch-User');
        // Navigation hints affect the response only. No GET or HEAD here can add an item.
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_SERVER['HTTP_SEC_FETCH_USER'] ?? '') === '?1') {
            header('Location: ' . $lavka_destination, true, 302);
        } else {
            // Do not turn a crawler burst into a second burst of redirected category renders.
            header('Content-Type: text/html; charset=UTF-8', true, 410);
            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                $link = htmlspecialchars($lavka_destination, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                echo '<!doctype html><meta name="viewport" content="width=device-width"><title>410</title><p><a href="' . $link . '">← ' . $link . '</a></p>';
            }
        }
        exit;
    }
    unset($lavka_destination);
}

/**
 * Copy DataViews' stylesheet into build/. Its package is marked
 * side-effect free, so a CSS import from JS gets dropped by the bundler;
 * PHP enqueues these files instead (WCW_Submissions_Page::enqueue_assets).
 */
const fs = require( 'fs' );
const path = require( 'path' );

const from = path.join( __dirname, '..', 'node_modules', '@wordpress', 'dataviews', 'build-style' );
const to = path.join( __dirname, '..', 'build' );

fs.mkdirSync( to, { recursive: true } );
fs.copyFileSync( path.join( from, 'style.css' ), path.join( to, 'dataviews.css' ) );
fs.copyFileSync( path.join( from, 'style-rtl.css' ), path.join( to, 'dataviews-rtl.css' ) );
console.log( 'Copied DataViews styles to build/.' );

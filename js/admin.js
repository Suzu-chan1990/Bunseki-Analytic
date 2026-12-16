/**
 * Bunseki Analytic – Admin scripts
 *
 * Tabs (last active tab is remembered per browser), auto-submit of the range
 * selector, endpoint self-test and the chunked access log importer.
 * Strings and URLs come from wp_localize_script (bunsekiAdmin).
 *
 * @since 1.3.1
 */
( function () {
    'use strict';

    var cfg  = window.bunsekiAdmin || {};
    var i18n = cfg.i18n || {};

    function $( id ) {
        return document.getElementById( id );
    }

    function fmt( str, num ) {
        return String( str || '' ).replace( '%d', String( num ) );
    }

    // ----------------------------------------------------------------
    // Tabs
    // ----------------------------------------------------------------
    function initTabs() {
        var tabs = document.querySelectorAll( '.bun-tab[data-target]' );
        if ( ! tabs.length ) return;

        function activate( tab ) {
            var target = tab.getAttribute( 'data-target' );
            tabs.forEach( function ( t ) { t.classList.remove( 'active' ); } );
            tab.classList.add( 'active' );
            document.querySelectorAll( '.bun-tab-content' ).forEach( function ( c ) {
                c.classList.remove( 'active' );
                c.style.display = 'none';
            } );
            var panel = $( target );
            if ( panel ) {
                panel.classList.add( 'active' );
                panel.style.display = 'block';
            }
            try { window.localStorage.setItem( 'bunseki_active_tab', target ); } catch ( e ) {}
        }

        tabs.forEach( function ( tab ) {
            tab.addEventListener( 'click', function () { activate( tab ); } );
        } );

        var saved = 'tab-overview';
        try { saved = window.localStorage.getItem( 'bunseki_active_tab' ) || saved; } catch ( e ) {}
        var start = document.querySelector( '.bun-tab[data-target="' + saved + '"]' ) || tabs[ 0 ];
        activate( start );
    }

    // ----------------------------------------------------------------
    // Range selector: submit on change
    // ----------------------------------------------------------------
    function initAutoSubmit() {
        document.querySelectorAll( 'select.bun-autosubmit' ).forEach( function ( sel ) {
            sel.addEventListener( 'change', function () {
                if ( sel.form ) sel.form.submit();
            } );
        } );
    }

    // ----------------------------------------------------------------
    // Endpoint self-test (stores nothing)
    // ----------------------------------------------------------------
    function initSelfTest() {
        var btn = $( 'bun-selftest' );
        var out = $( 'bun-selftest-result' );
        if ( ! btn || ! out || ! cfg.trackUrl ) return;

        btn.addEventListener( 'click', function () {
            var fd = new FormData();
            fd.append( 'selftest', '1' );
            out.textContent = '...';
            fetch( cfg.trackUrl, { method: 'POST', body: fd } )
                .then( function ( r ) {
                    out.textContent = ( r.status === 204 )
                        ? '✅ OK (204)'
                        : '❌ HTTP ' + r.status + ( r.status === 404 ? ' - ' + ( i18n.routeNotFound || '' ) : '' );
                } )
                .catch( function () {
                    out.textContent = '❌ ' + ( i18n.requestFailed || '' );
                } );
        } );
    }

    // ----------------------------------------------------------------
    // Log importer (2,500 lines per AJAX request)
    // ----------------------------------------------------------------
    function initImporter() {
        var btn = $( 'btn-import' );
        if ( ! btn ) return;

        var importOffset = 0;
        var totalParsed  = 0;

        function fail( msg ) {
            window.alert( ( i18n.errorPrefix || '' ) + msg );
            btn.disabled = false;
        }

        function processChunk( file ) {
            var fd = new FormData();
            fd.append( 'action', 'bunseki_import_log' );
            fd.append( 'file', file );
            fd.append( 'offset', importOffset );
            fd.append( 'nonce', $( 'bunseki_import_nonce' ).value );

            fetch( cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' } )
                .then( function ( res ) { return res.json(); } )
                .then( function ( data ) {
                    if ( data && data.success ) {
                        importOffset = data.data.offset;
                        totalParsed += data.data.parsed;
                        $( 'import-status' ).textContent = fmt( i18n.progress, totalParsed );

                        if ( data.data.done ) {
                            $( 'import-bar' ).style.width = '100%';
                            $( 'import-status' ).textContent = '✅ ' + fmt( i18n.complete, totalParsed );
                            btn.disabled = false;
                        } else {
                            // Simple progress animation (total size unknown)
                            var w = Math.min( 95, Math.floor( ( totalParsed % 100000 ) / 1000 ) );
                            $( 'import-bar' ).style.width = w + '%';
                            processChunk( file );
                        }
                    } else {
                        var msg = ( data && data.data ) ? data.data
                            : ( ( data && data.message ) ? data.message : ( i18n.unknownError || '' ) );
                        fail( msg );
                    }
                } )
                .catch( function ( err ) {
                    window.alert( i18n.badJson || '' );
                    window.console && window.console.error( err );
                    btn.disabled = false;
                } );
        }

        btn.addEventListener( 'click', function () {
            var file = $( 'log_path' ).value;
            if ( ! file ) {
                window.alert( i18n.enterPath || '' );
                return;
            }
            btn.disabled = true;
            $( 'import-progress' ).style.display = 'block';
            $( 'import-status' ).textContent = i18n.reading || '';
            importOffset = 0;
            totalParsed  = 0;
            processChunk( file );
        } );
    }

    function init() {
        initTabs();
        initAutoSubmit();
        initSelfTest();
        initImporter();
    }

    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', init );
    } else {
        init();
    }
} )();

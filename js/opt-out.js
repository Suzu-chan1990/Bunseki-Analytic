/**
 * Bunseki Analytic – Opt-out button for the [bunseki_opt_out] shortcode
 *
 * Sets the bunseki_dnt cookie for one year; b-core.js stops tracking when it is present.
 *
 * @since 1.3.1
 */
( function () {
    document.addEventListener( 'click', function ( e ) {
        var btn = e.target.closest( '.bunseki-opt-out-button' );
        if ( ! btn ) return;

        document.cookie = 'bunseki_dnt=1; max-age=31536000; path=/; SameSite=Lax';
        btn.disabled = true;

        var status = btn.parentNode.querySelector( '.bunseki-opt-out-status' );
        if ( status ) status.textContent = btn.getAttribute( 'data-done' ) || '';
    } );
} )();

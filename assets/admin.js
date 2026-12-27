/* Feed Mismatch Checker admin screen. No dependencies. */
( function () {
	'use strict';
	if ( typeof window.RSFMC === 'undefined' ) {
		return;
	}
	var cfg = window.RSFMC;
	var $ = function ( s ) { return document.querySelector( s ); };
	var form = $( '#fmc-form' );
	var status = $( '#fmc-status' );
	var jobId = cfg.job;
	var busy = false;
	function setBusy( value ) {
		busy = value;
		document.querySelectorAll( '#fmc-form input, #fmc-form select, #fmc-run, #fmc-remap, #fmc-start, #fmc-resume, #fmc-clear' ).forEach( function ( el ) {
			el.disabled = value;
		} );
	}

	function say( text, isError ) {
		if ( status ) {
			status.textContent = text;
			status.className = isError ? 'fmc-error' : '';
		}
	}

	function post( action, data ) {
		var body = data instanceof FormData ? data : new FormData();
		body.set( 'job_id', jobId || '' );
		body.append( 'action', 'rsfmc_' + action );
		body.append( 'nonce', cfg.nonce );
		return fetch( cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json().then( function ( j ) {
					if ( ! r.ok || ! j || ! j.success ) {
						var err = new Error( j && j.data && j.data.message ? j.data.message : cfg.i18n.failed );
						err.stop = true;
						throw err;
					}
					return j;
				} );
			} )
			.then( function ( j ) {
				return j.data;
			} );
	}

	function settingsData() {
		var fd = new FormData();
		[ 'match_mode', 'prefix', 'suffix', 'tax_mode' ].forEach( function ( n ) {
			fd.append( n, form.elements[ n ].value );
		} );
		fd.append( 'check_page', form.elements.check_page.checked ? '1' : '0' );
		fd.append( 'check_images', form.elements.check_images.checked ? '1' : '0' );
		return fd;
	}

	function showPreview( d ) {
		if ( d.status === 'importing' ) {
			say( cfg.i18n.reading + ' ' + d.total );
			var fd = new FormData();
			fd.append( 'id', d.id );
			fd.append( 'position', d.position );
			return post( 'import', fd ).then( showPreview );
		}
		jobId = d.id;
		$( '#fmc-source' ).textContent = d.source || '';
		[ $( '#fmc-report' ), $( '#fmc-resume' ) && $( '#fmc-resume' ).closest( '.fmc-card' ) ].forEach( function ( old ) {
			if ( old ) { old.remove(); }
		} );
		var box = $( '#fmc-preview' );
		var tb = box.querySelector( 'tbody' );
		tb.textContent = '';
		d.preview.forEach( function ( p ) {
			var tr = document.createElement( 'tr' );
			[ p.feed_id, p.title, p.by, p.store ].forEach( function ( v, i ) {
				var td = document.createElement( 'td' );
				td.textContent = v;
				if ( i === 2 && ( v === 'none' || v === 'ambiguous' ) ) {
					td.className = 'fmc-bad';
				}
				tr.appendChild( td );
			} );
			tb.appendChild( tr );
		} );
		var hint = $( '#fmc-prefix-hint' );
		if ( d.prefix ) {
			hint.hidden = false;
			hint.textContent = cfg.i18n.hint.replace( '%s', function () { return d.prefix; } );
		} else {
			hint.hidden = true;
		}
		box.hidden = false;
		say( cfg.i18n.read.replace( '%d', d.total ) );
	}

	function run( container ) {
		var bar = container.querySelector( '.fmc-progress' );
		bar.hidden = false;
		var fill = bar.querySelector( '.fmc-bar' );
		setBusy( true );
		var retries = 0;
		( function next() {
			post( 'step', settingsData() ).then( function ( d ) {
				retries = 0;
				fill.style.width = ( d.total ? Math.round( 100 * d.done / d.total ) : 100 ) + '%';
				say( cfg.i18n.checking.replace( '%1$d', d.done ).replace( '%2$d', d.total ) );
				if ( d.status === 'done' ) {
					window.location.assign( d.reload );
					return;
				}
				next();
			} ).catch( function ( e ) {
				if ( ! e.stop && retries++ < 3 ) {
					setTimeout( next, 2000 * retries );
					return;
				}
				say( e.message, true );
				setBusy( false );
			} );
		} )();
	}

	if ( form ) {
		form.addEventListener( 'submit', function ( ev ) {
			ev.preventDefault();
			if ( busy ) { return; }
			var fd = new FormData( form );
			if ( form.elements.feed_file.files.length ) {
				fd.set( 'file_selected', '1' );
				fd.delete( 'feed_url' );
			}
			fd.set( 'check_page', form.elements.check_page.checked ? '1' : '0' );
			fd.set( 'check_images', form.elements.check_images.checked ? '1' : '0' );
			say( cfg.i18n.reading );
			setBusy( true );
			post( 'start', fd ).then( showPreview ).catch( function ( e ) { say( e.message, true ); } )
				.then( function () { setBusy( false ); } );
		} );
	}
	var remap = $( '#fmc-remap' );
	if ( remap ) {
		remap.addEventListener( 'click', function () {
			setBusy( true );
			post( 'remap', settingsData() ).then( showPreview ).catch( function ( e ) { say( e.message, true ); } )
				.then( function () { setBusy( false ); } );
		} );
	}
	var runBtn = $( '#fmc-run' );
	if ( runBtn ) {
		runBtn.addEventListener( 'click', function () { run( $( '#fmc-preview' ) ); } );
	}
	var resume = $( '#fmc-resume' );
	if ( resume ) {
		resume.addEventListener( 'click', function () { run( resume.closest( '.fmc-card' ) ); } );
	}
	var clear = $( '#fmc-clear' );
	if ( clear ) {
		clear.addEventListener( 'click', function () {
			setBusy( true );
			post( 'clear' ).then( function () { window.location.href = window.location.pathname + '?page=reliascrape-feed-mismatch-checker'; } )
				.catch( function ( e ) { setBusy( false ); say( e.message, true ); } );
		} );
	}
	if ( cfg.preview ) {
		showPreview( cfg.preview );
	}
} )();

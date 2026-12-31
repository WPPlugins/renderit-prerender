/* Renderit admin: bot test, migration compare, notice dismissal. No dependencies. */
( function () {
	'use strict';
	var cfg = window.RenderitAdmin || {};

	function post( action, data ) {
		var body = new URLSearchParams( Object.assign( { action: action, nonce: cfg.nonce }, data ) );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} );
	}

	function el( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) { n.className = cls; }
		if ( text !== undefined ) { n.textContent = text; }
		return n;
	}

	function fmt( n ) {
		return typeof n === 'number' ? n.toLocaleString() : ( n === undefined || n === null || n === '' ? '—' : String( n ) );
	}

	function fail( box, json ) {
		box.textContent = '';
		box.appendChild( el( 'p', 'rdt-st--error', ( json && json.data && json.data.message ) || cfg.i18n.failed ) );
	}

	// Bot test: { ok, bot, words_prerendered, words_raw, status, message }
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '[data-renderit-bot-test]' );
		if ( ! btn ) { return; }
		var box = document.getElementById( 'rdt-bot-result' );
		var url = document.getElementById( 'rdt-test-url' ).value;
		btn.disabled = true;
		box.textContent = cfg.i18n.running;
		post( 'renderit_bot_test', { url: url } ).then( function ( json ) {
			if ( ! json.success ) { return fail( box, json ); }
			var d = json.data;
			box.textContent = '';
			box.appendChild( el( 'p', d.ok ? 'rdt-st--ok' : 'rdt-st--error', d.message || '' ) );
			var dl = el( 'dl', 'rdt-dl' );
			[ [ 'Bot', d.bot ], [ 'Words with Renderit', fmt( d.words_prerendered ) ], [ 'Words without', fmt( d.words_raw ) ], [ 'HTTP status', d.status ] ].forEach( function ( r ) {
				dl.appendChild( el( 'dt', '', r[0] ) );
				dl.appendChild( el( 'dd', '', fmt( r[1] ) ) );
			} );
			box.appendChild( dl );
		} ).catch( function () { fail( box ); } ).finally( function () { btn.disabled = false; } );
	} );

	// Migration compare: { wordpress: {...}, new_raw: {...}, new_prerendered: {...}, warnings: [] }
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '[data-renderit-compare]' );
		if ( ! btn ) { return; }
		var box = document.getElementById( 'rdt-cmp-result' );
		btn.disabled = true;
		box.textContent = cfg.i18n.running;
		post( 'renderit_compare', {
			wp_url: document.getElementById( 'rdt-cmp-a' ).value,
			new_url: document.getElementById( 'rdt-cmp-b' ).value
		} ).then( function ( json ) {
			if ( ! json.success ) { return fail( box, json ); }
			var d = json.data;
			var cols = [ [ 'WordPress today', d.wordpress || {} ], [ 'New site, as bots see it', d.new_raw || {} ], [ 'New site with Renderit', d.new_prerendered || {} ] ];
			var rows = [ [ 'Words', 'words' ], [ 'Title', 'title' ], [ 'Meta description', 'meta_description' ], [ 'H1', 'h1' ], [ 'Internal links', 'links' ], [ 'Structured data', 'schema' ] ];
			var wrap = el( 'div', 'rdt-table-wrap' );
			var t = el( 'table', 'rdt-table' );
			var head = el( 'tr' );
			head.appendChild( el( 'th', '', '' ) );
			cols.forEach( function ( c ) { head.appendChild( el( 'th', '', c[0] ) ); } );
			t.appendChild( head );
			rows.forEach( function ( r ) {
				var tr = el( 'tr' );
				tr.appendChild( el( 'th', '', r[0] ) );
				cols.forEach( function ( c ) { tr.appendChild( el( 'td', '', fmt( c[1][ r[1] ] ) ) ); } );
				t.appendChild( tr );
			} );
			wrap.appendChild( t );
			box.textContent = '';
			( d.warnings || [] ).forEach( function ( w ) { box.appendChild( el( 'p', 'rdt-st--error', w ) ); } );
			box.appendChild( wrap );
		} ).catch( function () { fail( box ); } ).finally( function () { btn.disabled = false; } );
	} );

	// Select the whole API key when its field is focused, ready to copy.
	document.addEventListener( 'focusin', function ( e ) {
		if ( e.target.matches && e.target.matches( '[data-renderit-select]' ) ) {
			e.target.select();
		}
	} );

	// Save the badge opt-in as soon as it is ticked or unticked.
	document.addEventListener( 'change', function ( e ) {
		if ( e.target.matches && e.target.matches( '[data-renderit-autosubmit]' ) && e.target.form ) {
			e.target.form.submit();
		}
	} );

	// Remember dismissed usage notices for this billing period.
	document.addEventListener( 'click', function ( e ) {
		if ( ! e.target.classList.contains( 'notice-dismiss' ) ) { return; }
		var n = e.target.closest( '.renderit-dismiss' );
		if ( n ) { post( 'renderit_dismiss', { level: n.dataset.level, period: n.dataset.period } ); }
	} );
}() );

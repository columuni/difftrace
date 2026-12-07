/**
 * DiffTrace WordPress admin interactivity:
 * - Chunked AJAX manual theme scanning with accessible progress updates
 * - Expandable inline diff previews with expand-all / collapse-all controls
 * - Destructive delete confirmation checkbox guard
 */
( function () {
	'use strict';

	function postAjax( ajaxUrl, params, fallbackErrorMessage ) {
		var body = new URLSearchParams();
		Object.keys( params ).forEach( function ( key ) {
			body.append( key, String( params[ key ] ) );
		} );

		return window.fetch( ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
			},
			body: body.toString()
		} ).then( function ( response ) {
			return response.json().catch( function () {
				return {
					success: false,
					data: { message: fallbackErrorMessage }
				};
			} );
		} );
	}

	function initDeleteConfirmGuard() {
		var confirmBox = document.getElementById( 'difftrace-confirm-delete' );
		var submitBtn  = document.getElementById( 'difftrace-execute-restore-btn' );

		if ( ! confirmBox || ! submitBtn ) {
			return;
		}

		function syncState() {
			submitBtn.disabled = ! confirmBox.checked;
		}

		syncState();
		confirmBox.addEventListener( 'change', syncState );
	}

	function initManualScanner() {
		var form        = document.getElementById( 'difftrace-manual-scan-form' );
		var button      = document.getElementById( 'difftrace-scan-now-btn' );
		var wrap        = document.getElementById( 'difftrace-scan-progress-wrap' );
		var progressBar = document.getElementById( 'difftrace-scan-progressbar' );
		var fill        = document.getElementById( 'difftrace-scan-progress-fill' );
		var statusText  = document.getElementById( 'difftrace-scan-status-text' );

		if ( ! form || ! button || ! wrap || ! progressBar || ! fill || ! statusText ) {
			return;
		}

		if ( typeof window.difftraceAdmin === 'undefined' || typeof window.fetch !== 'function' ) {
			return;
		}

		var cfg  = window.difftraceAdmin;
		var i18n = cfg.i18n || {};

		function setProgress( percent, text ) {
			var clamped = Math.max( 0, Math.min( 100, Math.round( percent ) ) );
			progressBar.setAttribute( 'aria-valuenow', String( clamped ) );
			fill.style.width = clamped + '%';
			statusText.textContent = text;
		}

		function formatProgress( processed, total ) {
			var template = i18n.progress || 'Scanning theme files: %1$d / %2$d...';
			return template
				.replace( '%1$d', String( processed ) )
				.replace( '%2$d', String( total ) );
		}

		function runBatches( lockToken, totalFiles ) {
			return postAjax(
				cfg.ajaxUrl,
				{
					action: 'difftrace_scan_batch',
					nonce: cfg.nonce,
					lock_token: lockToken
				},
				i18n.errorGeneric || 'Scan failed.'
			).then( function ( payload ) {
				if ( ! payload || ! payload.success ) {
					var errMsg = ( payload && payload.data && payload.data.message )
						? payload.data.message
						: ( i18n.errorGeneric || 'Scan failed.' );
					throw new Error( errMsg );
				}

				var data      = payload.data || {};
				var total     = Number( data.total_files || totalFiles || 0 );
				var processed = Number( data.processed_files || 0 );

				if ( data.done ) {
					var doneMsg = Number( data.error_count || 0 ) > 0
						? ( i18n.completedErrors || data.message || 'Scan completed with errors.' )
						: ( i18n.completed || data.message || 'Scan completed.' );
					setProgress( 100, doneMsg );
					window.setTimeout( function () {
						window.location.reload();
					}, 800 );
					return;
				}

				var pct = total > 0 ? ( processed / total ) * 95 : 50;
				setProgress( pct, processed >= total ? ( i18n.finalizing || 'Finalizing...' ) : formatProgress( processed, total ) );

				return runBatches( lockToken, total );
			} );
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();

			button.disabled = true;
			wrap.hidden     = false;
			setProgress( 5, i18n.starting || 'Starting scan...' );

			postAjax(
				cfg.ajaxUrl,
				{
					action: 'difftrace_scan_start',
					nonce: cfg.nonce
				},
				i18n.errorGeneric || 'Scan failed.'
			).then( function ( payload ) {
				if ( ! payload || ! payload.success ) {
					var errMsg = ( payload && payload.data && payload.data.message )
						? payload.data.message
						: ( i18n.errorGeneric || 'Scan failed.' );
					throw new Error( errMsg );
				}

				var data = payload.data || {};
				if ( data.done ) {
					setProgress( 100, i18n.completed || data.message || 'Scan completed.' );
					window.setTimeout( function () {
						window.location.reload();
					}, 800 );
					return;
				}

				var total = Number( data.total_files || 0 );
				setProgress( 10, formatProgress( 0, total ) );
				return runBatches( String( data.lock_token || '' ), total );
			} ).catch( function ( err ) {
				setProgress( 0, ( err && err.message ) ? err.message : ( i18n.errorGeneric || 'Scan failed.' ) );
				button.disabled = false;
			} );
		} );
	}

	function initInlineDiffs() {
		var table = document.querySelector( '.difftrace-history-table' );
		if ( ! table ) {
			return;
		}

		if ( typeof window.difftraceAdmin === 'undefined' || typeof window.fetch !== 'function' || ! window.difftraceAdmin.diffNonce ) {
			return;
		}

		var toggles = Array.prototype.slice.call( table.querySelectorAll( '.difftrace-inline-toggle' ) );
		if ( ! toggles.length ) {
			return;
		}

		var cfg           = window.difftraceAdmin;
		var i18n          = cfg.i18n || {};
		var bulkWrap      = document.getElementById( 'difftrace-bulk-diff-controls' );
		var expandAllBtn  = document.getElementById( 'difftrace-expand-all-btn' );
		var collapseAllBtn = document.getElementById( 'difftrace-collapse-all-btn' );
		var bulkStatus    = document.getElementById( 'difftrace-bulk-diff-status' );
		var returnFilters = {};
		var inFlight      = {};
		var reqSeq        = 0;
		var bulkRunId     = 0;

		if ( bulkWrap && bulkWrap.dataset.returnFilters ) {
			try {
				var parsed = JSON.parse( bulkWrap.dataset.returnFilters );
				if ( parsed && typeof parsed === 'object' && ! Array.isArray( parsed ) ) {
					returnFilters = parsed;
				}
			} catch ( e ) {
				returnFilters = {};
			}
		}

		// Progressively enhance: show inline toggle buttons and bulk controls, hide fallback full-page links.
		toggles.forEach( function ( btn ) {
			btn.hidden = false;
		} );
		Array.prototype.slice.call( table.querySelectorAll( '.difftrace-diff-fallback-link' ) ).forEach( function ( link ) {
			link.hidden = true;
		} );
		if ( bulkWrap ) {
			bulkWrap.hidden = false;
		}

		function getInlineRow( revisionId ) {
			return document.getElementById( 'difftrace-inline-diff-' + String( revisionId ) );
		}

		function getToggleButton( revisionId ) {
			return table.querySelector( '.difftrace-inline-toggle[data-revision-id="' + String( revisionId ) + '"]' );
		}

		function getParentRow( revisionId ) {
			return table.querySelector( 'tr.difftrace-history-row[data-revision-id="' + String( revisionId ) + '"]' );
		}

		function syncBulkButtons() {
			if ( ! expandAllBtn || ! collapseAllBtn ) {
				return;
			}

			var expandedCount = 0;
			var loadedAndOpen = 0;

			toggles.forEach( function ( btn ) {
				var revId = btn.dataset.revisionId;
				var row   = getInlineRow( revId );
				if ( row && ! row.hidden ) {
					expandedCount++;
					if ( row.dataset.loaded === '1' ) {
						loadedAndOpen++;
					}
				}
			} );

			collapseAllBtn.disabled = expandedCount === 0;
			expandAllBtn.disabled   = loadedAndOpen === toggles.length;
		}

		function setRowExpanded( revisionId, expanded ) {
			var row       = getInlineRow( revisionId );
			var toggleBtn = getToggleButton( revisionId );
			var parentRow = getParentRow( revisionId );

			if ( row ) {
				row.hidden = ! expanded;
			}
			if ( parentRow ) {
				parentRow.classList.toggle( 'is-expanded', expanded );
			}
			if ( toggleBtn ) {
				toggleBtn.setAttribute( 'aria-expanded', expanded ? 'true' : 'false' );
				toggleBtn.textContent = expanded
					? ( toggleBtn.dataset.labelClose || i18n.inlineCollapseLabel || 'Collapse' )
					: ( toggleBtn.dataset.labelOpen || i18n.inlineExpandLabel || 'Open Diff' );
				toggleBtn.classList.toggle( 'button-primary', expanded );
			}
		}

		function renderLoading( body ) {
			body.textContent = '';
			var p = document.createElement( 'p' );
			p.className   = 'difftrace-inline-loading';
			p.textContent = i18n.inlineLoading || 'Loading diff...';
			body.appendChild( p );
		}

		function renderError( body, revisionId, message ) {
			body.textContent = '';

			var notice = document.createElement( 'div' );
			notice.className = 'notice notice-error inline';

			var p = document.createElement( 'p' );
			p.className = 'difftrace-inline-error-box';

			var span = document.createElement( 'span' );
			span.textContent = message || i18n.inlineError || 'Failed to load diff.';

			var retryBtn = document.createElement( 'button' );
			retryBtn.type = 'button';
			retryBtn.className = 'button button-small difftrace-inline-retry';
			retryBtn.dataset.revisionId = String( revisionId );
			retryBtn.textContent = i18n.inlineRetry || 'Retry';

			p.appendChild( span );
			p.appendChild( retryBtn );
			notice.appendChild( p );
			body.appendChild( notice );
		}

		function loadInlineDiff( revisionId, scope ) {
			var row = getInlineRow( revisionId );
			if ( ! row ) {
				return Promise.resolve( false );
			}

			var body = row.querySelector( '.difftrace-inline-diff-body' );
			if ( ! body ) {
				return Promise.resolve( false );
			}

			var targetScope = scope === 'all' ? 'all' : 'context';
			var myReqId     = ++reqSeq;
			inFlight[ revisionId ] = myReqId;
			row.dataset.scope = targetScope;

			renderLoading( body );

			var params = {
				action: 'difftrace_inline_diff',
				nonce: cfg.diffNonce,
				revision_id: String( revisionId ),
				diff_scope: targetScope
			};

			Object.keys( returnFilters ).forEach( function ( key ) {
				if ( key !== 'action' && key !== 'nonce' && key !== 'revision_id' && key !== 'diff_scope' ) {
					params[ key ] = String( returnFilters[ key ] );
				}
			} );

			return postAjax(
				cfg.ajaxUrl,
				params,
				i18n.inlineError || 'Failed to load diff.'
			).then( function ( payload ) {
				if ( inFlight[ revisionId ] !== myReqId ) {
					return false;
				}

				if ( ! payload || ! payload.success || ! payload.data || typeof payload.data.html !== 'string' ) {
					var errMsg = ( payload && payload.data && payload.data.message )
						? payload.data.message
						: ( i18n.inlineError || 'Failed to load diff.' );
					row.dataset.loaded = '0';
					renderError( body, revisionId, errMsg );
					syncBulkButtons();
					return false;
				}

				body.innerHTML     = payload.data.html;
				row.dataset.loaded = '1';
				row.dataset.scope  = payload.data.diff_scope || targetScope;
				syncBulkButtons();
				return true;
			} ).catch( function () {
				if ( inFlight[ revisionId ] !== myReqId ) {
					return false;
				}
				row.dataset.loaded = '0';
				renderError( body, revisionId, i18n.inlineError || 'Failed to load diff.' );
				syncBulkButtons();
				return false;
			} );
		}

		function formatBulkLoading( done, total ) {
			var template = i18n.inlineBulkLoading || 'Loading diffs: %1$d / %2$d...';
			return template
				.replace( '%1$d', String( done ) )
				.replace( '%2$d', String( total ) );
		}

		function formatBulkDone( count ) {
			var template = i18n.inlineBulkDone || 'Expanded %d diffs.';
			return template.replace( '%d', String( count ) );
		}

		table.addEventListener( 'click', function ( event ) {
			var toggleBtn = event.target.closest( '.difftrace-inline-toggle' );
			if ( toggleBtn ) {
				var revId = toggleBtn.dataset.revisionId;
				var row   = getInlineRow( revId );
				if ( ! revId || ! row ) {
					return;
				}

				var willExpand = row.hidden;
				setRowExpanded( revId, willExpand );
				syncBulkButtons();

				if ( willExpand && row.dataset.loaded !== '1' ) {
					loadInlineDiff( revId, row.dataset.scope || 'context' );
				}
				return;
			}

			var scopeBtn = event.target.closest( '.difftrace-inline-scope-toggle' );
			if ( scopeBtn ) {
				var scopeRevId  = scopeBtn.dataset.revisionId;
				var targetScope = scopeBtn.dataset.targetScope || 'all';
				if ( scopeRevId ) {
					scopeBtn.disabled = true;
					loadInlineDiff( scopeRevId, targetScope );
				}
				return;
			}

			var retryBtn = event.target.closest( '.difftrace-inline-retry' );
			if ( retryBtn ) {
				var retryRevId = retryBtn.dataset.revisionId;
				var retryRow   = getInlineRow( retryRevId );
				if ( retryRevId && retryRow ) {
					loadInlineDiff( retryRevId, retryRow.dataset.scope || 'context' );
				}
			}
		} );

		if ( expandAllBtn ) {
			expandAllBtn.addEventListener( 'click', function () {
				var myRun = ++bulkRunId;
				var queue = [];

				toggles.forEach( function ( btn ) {
					var revId = btn.dataset.revisionId;
					var row   = getInlineRow( revId );
					if ( ! revId || ! row ) {
						return;
					}
					setRowExpanded( revId, true );
					if ( row.dataset.loaded !== '1' ) {
						queue.push( revId );
					}
				} );

				syncBulkButtons();

				if ( ! queue.length ) {
					if ( bulkStatus ) {
						bulkStatus.textContent = formatBulkDone( toggles.length );
					}
					return;
				}

				expandAllBtn.disabled = true;

				var total     = queue.length;
				var completed = 0;
				var cursor    = 0;
				var maxConc   = 3;

				if ( bulkStatus ) {
					bulkStatus.textContent = formatBulkLoading( 0, total );
				}

				function runWorker() {
					if ( myRun !== bulkRunId || cursor >= queue.length ) {
						return Promise.resolve();
					}

					var revId = queue[ cursor++ ];
					return loadInlineDiff( revId, 'context' ).then( function () {
						if ( myRun !== bulkRunId ) {
							return;
						}
						completed++;
						if ( bulkStatus ) {
							bulkStatus.textContent = formatBulkLoading( completed, total );
						}
						return runWorker();
					} );
				}

				var workers = [];
				var count   = Math.min( maxConc, queue.length );
				for ( var i = 0; i < count; i++ ) {
					workers.push( runWorker() );
				}

				Promise.all( workers ).then( function () {
					if ( myRun !== bulkRunId ) {
						return;
					}
					if ( bulkStatus ) {
						bulkStatus.textContent = formatBulkDone( toggles.length );
					}
					syncBulkButtons();
				} );
			} );
		}

		if ( collapseAllBtn ) {
			collapseAllBtn.addEventListener( 'click', function () {
				++bulkRunId;
				toggles.forEach( function ( btn ) {
					var revId = btn.dataset.revisionId;
					if ( revId ) {
						setRowExpanded( revId, false );
					}
				} );
				if ( bulkStatus ) {
					bulkStatus.textContent = '';
				}
				syncBulkButtons();
			} );
		}

		syncBulkButtons();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			initDeleteConfirmGuard();
			initManualScanner();
			initInlineDiffs();
		} );
	} else {
		initDeleteConfirmGuard();
		initManualScanner();
		initInlineDiffs();
	}
}() );

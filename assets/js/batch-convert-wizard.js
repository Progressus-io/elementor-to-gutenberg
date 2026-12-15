/* global navigator */
( function ( window, document ) {
	'use strict';

	if ( ! window.blockshiftBatchWizard ) {
		return;
	}

	const data = window.blockshiftBatchWizard;
	const root = document.getElementById( 'blockshift-batch-convert-root' );
	if ( ! root ) {
		return;
	}

	const STATUS_BADGES = {
		converted: {
			labelKey: 'statusConverted',
			className: 'blockshift-status-converted',
		},
		not_converted: {
			labelKey: 'statusNotConverted',
			className: 'blockshift-status-not_converted',
		},
		partial: {
			labelKey: 'statusPartial',
			className: 'blockshift-status-partial',
		},
		error: { labelKey: 'statusError', className: 'blockshift-status-error' },
		skipped: {
			labelKey: 'statusSkipped',
			className: 'blockshift-status-skipped',
		},
	};

	const RESULT_STATUS = {
		success: { labelKey: 'statusConverted', badge: 'converted' },
		error: { labelKey: 'statusError', badge: 'error' },
		skipped: { labelKey: 'statusSkipped', badge: 'skipped' },
		partial: { labelKey: 'statusPartial', badge: 'partial' },
	};

	function formatString( template, ...values ) {
		if ( typeof template !== 'string' ) {
			return '';
		}

		let nextIndex = 0;
		return template.replace(
			/%(?:([0-9]+)\$)?([sd])/g,
			function ( match, index ) {
				const valueIndex = index
					? parseInt( index, 10 ) - 1
					: nextIndex++;
				const value = values[ valueIndex ];
				return value !== undefined ? value : match;
			}
		);
	}

	/**
	 * "1 header" / "2 headers": a count with the noun in the right number.
	 *
	 * @param {number} count    Number to show.
	 * @param {string} singular Noun for one.
	 * @param {string} plural   Noun for any other number.
	 * @return {string} Count and noun.
	 */
	function countLabel( count, singular, plural ) {
		const n = Number( count ) || 0;
		return n + ' ' + ( 1 === n ? singular : plural );
	}

	function formatDuration( seconds ) {
		if ( ! seconds || seconds <= 0 ) {
			return '0s';
		}
		const total = Math.round( seconds );
		const mins = Math.floor( total / 60 );
		const secs = total % 60;
		const parts = [];
		if ( mins > 0 ) {
			parts.push( mins + 'm' );
		}
		parts.push( secs + 's' );
		return parts.join( ' ' );
	}

	function createElement( tag, className, text ) {
		const el = document.createElement( tag );
		if ( className ) {
			el.className = className;
		}
		if ( text ) {
			el.textContent = text;
		}
		return el;
	}

	function createButton( label, className ) {
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = className;
		button.textContent = label;
		return button;
	}

	class WizardApp {
		constructor( rootEl, config ) {
			this.root = rootEl;
			this.config = config;
			this.strings = config.strings || {};
			this.pages = Array.isArray( config.pages )
				? config.pages.slice()
				: [];
			this.postTypes = Array.isArray( config.postTypes )
				? config.postTypes.slice()
				: [];
			this.themes = config.themes || {
				currentTheme: null,
				installedBlockThemes: [],
				suggestedCoreThemes: [],
			};
			this.templates = config.templates || {
				headers: [],
				footers: [],
				defaults: { header: 0, footer: 0 },
				counts: { headers: 0, footers: 0 },
			};
			// The server refuses these two operations without the matching
			// capability, so the wizard must not offer them either. Default to
			// false: an unknown capability is not a granted one.
			this.userCanSwitchTheme = !! config.userCanSwitchTheme;
			this.userCanManageTemplateParts =
				!! config.userCanManageTemplateParts;
			this.state = {
				currentStep: 'intro',
				siteType: '',
				mode: 'auto',
				modeSelection: 'auto',
				selectedPageIds: new Set(),
				selectedHeaderIds: new Set(),
				selectedFooterIds: new Set(),
				defaultHeaderId: 0,
				defaultFooterId: 0,
				skipConverted: true,
				reconvertOutdated: false,
				replaceThemeParts: null,
				conflictPolicy: 'skip',
				tablePage: 1,
				perPage: 10,
				notice: null,
				isSubmitting: false,
				job: null,
				pollTimer: null,
				lastPayload: null,
				resumed: false,
				refreshing: false,
				selectedThemeSlug: this.getCurrentThemeSlug(),
				changeTheme: false,
				copyCustomCss: true,
				filterStatus: 'all',
				feedbackCheckedIds: new Set(),
				searchQuery: '',
				activeTab: this.postTypes.length
					? this.postTypes[ 0 ].slug
					: '',
			};

			if ( config.activeJob && config.activeJob.id ) {
				this.state.job = config.activeJob;
				this.state.currentStep = 'progress';
				this.state.mode = config.activeJob.mode || 'auto';
				this.state.modeSelection = this.state.mode;
				this.state.resumed = config.activeJob.status !== 'completed';
				if ( this.state.resumed ) {
					this.startPolling();
				}
			}
		}

		init() {
			if ( ! this.state.job ) {
				this.resetSelectionForMode( this.state.modeSelection );
			}
			this.render();
			this.loadThemeScreenshots();
		}

		/**
		 * Fetch the screenshots of suggested themes that are not installed,
		 * once the wizard is on screen.
		 */
		loadThemeScreenshots() {
			const suggested = Array.isArray( this.themes.suggestedCoreThemes )
				? this.themes.suggestedCoreThemes
				: [];
			if ( ! suggested.some( ( theme ) => ! theme.screenshot ) ) {
				return;
			}

			this.request( 'blockshift_theme_screenshots', {} )
				.then( ( data ) => {
					const screenshots = ( data && data.screenshots ) || {};
					let changed = false;
					suggested.forEach( ( theme ) => {
						if ( ! theme.screenshot && screenshots[ theme.slug ] ) {
							theme.screenshot = screenshots[ theme.slug ];
							changed = true;
						}
					} );
					if ( changed && this.state.currentStep === 'theme' ) {
						this.render();
					}
				} )
				.catch( () => {} );
		}

		resetSelectionForMode( mode ) {
			const defaultHeader =
				this.templates && this.templates.defaults
					? Number( this.templates.defaults.header ) || 0
					: 0;
			const defaultFooter =
				this.templates && this.templates.defaults
					? Number( this.templates.defaults.footer ) || 0
					: 0;

			if ( mode === 'auto' ) {
				this.state.mode = 'auto';
				this.state.modeSelection = 'auto';
				this.state.selectedPageIds = new Set(
					this.pages.map( ( page ) => page.id )
				);
				this.state.selectedHeaderIds = new Set(
					this.getTemplatesFor( 'header' ).map( ( template ) =>
						Number( template.id )
					)
				);
				this.state.selectedFooterIds = new Set(
					this.getTemplatesFor( 'footer' ).map( ( template ) =>
						Number( template.id )
					)
				);
				this.state.defaultHeaderId = this.pickDefaultTemplate(
					'header',
					this.state.selectedHeaderIds,
					defaultHeader
				);
				this.state.defaultFooterId = this.pickDefaultTemplate(
					'footer',
					this.state.selectedFooterIds,
					defaultFooter
				);
				this.state.skipConverted = true;
				this.state.tablePage = 1;
			} else {
				this.state.mode = 'custom';
				this.state.modeSelection = 'custom';
				this.state.selectedPageIds = new Set();
				this.state.selectedHeaderIds = new Set(
					this.getTemplatesFor( 'header' ).map( ( template ) =>
						Number( template.id )
					)
				);
				this.state.selectedFooterIds = new Set(
					this.getTemplatesFor( 'footer' ).map( ( template ) =>
						Number( template.id )
					)
				);
				this.state.defaultHeaderId = this.pickDefaultTemplate(
					'header',
					this.state.selectedHeaderIds,
					defaultHeader
				);
				this.state.defaultFooterId = this.pickDefaultTemplate(
					'footer',
					this.state.selectedFooterIds,
					defaultFooter
				);
				this.state.skipConverted = false;
				// Custom mode used to arm "overwrite" here without saying so.
				// The non-destructive policy is the default in every mode; the
				// conflicts step lets the user choose otherwise.
				this.state.conflictPolicy = 'skip';
				this.state.tablePage = 1;
			}

			this.ensureDefaultTemplate( 'header' );
			this.ensureDefaultTemplate( 'footer' );
		}

		getTemplatesFor( type ) {
			if ( type === 'header' ) {
				return Array.isArray( this.templates.headers )
					? this.templates.headers
					: [];
			}
			if ( type === 'footer' ) {
				return Array.isArray( this.templates.footers )
					? this.templates.footers
					: [];
			}
			return [];
		}

		getTemplateById( id ) {
			const targetId = Number( id );
			const header = this.getTemplatesFor( 'header' ).find(
				( template ) => Number( template.id ) === targetId
			);
			if ( header ) {
				return header;
			}
			return (
				this.getTemplatesFor( 'footer' ).find(
					( template ) => Number( template.id ) === targetId
				) || null
			);
		}

		pickDefaultTemplate( type, selectedSet, fallbackId ) {
			if ( fallbackId && selectedSet.has( fallbackId ) ) {
				return fallbackId;
			}
			const iterator = selectedSet.values();
			const first = iterator.next();
			if ( ! first.done ) {
				return first.value;
			}
			return 0;
		}

		ensureDefaultTemplate( type ) {
			const key =
				type === 'header' ? 'defaultHeaderId' : 'defaultFooterId';
			const set =
				type === 'header'
					? this.state.selectedHeaderIds
					: this.state.selectedFooterIds;
			if ( ! set.size ) {
				this.state[ key ] = 0;
				return;
			}
			if ( ! set.has( this.state[ key ] ) ) {
				this.state[ key ] = this.pickDefaultTemplate( type, set, 0 );
			}
		}

		resetThemeSelection() {
			this.state.selectedThemeSlug = this.getCurrentThemeSlug();
			this.state.changeTheme = false;
			this.state.copyCustomCss = true;
		}

		getCurrentThemeSlug() {
			return (
				( this.themes.currentTheme && this.themes.currentTheme.slug ) ||
				''
			);
		}

		getCurrentThemeName() {
			return (
				( this.themes.currentTheme && this.themes.currentTheme.name ) ||
				''
			);
		}

		isCurrentThemeBlock() {
			return !! (
				this.themes.currentTheme &&
				this.themes.currentTheme.isBlockTheme
			);
		}

		/**
		 * Whether the run should make the converted default header and footer the theme's own.
		 * Until the user decides, it follows the theme choice: on when switching theme, off when keeping it.
		 *
		 * @return {boolean} True when the theme's header and footer are to be replaced.
		 */
		shouldReplaceThemeParts() {
			return null === this.state.replaceThemeParts
				? this.willChangeTheme()
				: this.state.replaceThemeParts;
		}

		willChangeTheme() {
			const targetSlug =
				this.state.selectedThemeSlug || this.getCurrentThemeSlug();
			return !! (
				targetSlug && targetSlug !== this.getCurrentThemeSlug()
			);
		}

		/**
		 * Name of the theme the run will leave active.
		 *
		 * @return {string} Theme name, falling back to its slug.
		 */
		getTargetThemeName() {
			const selectedTheme = this.getSelectedTheme();
			return (
				( selectedTheme && selectedTheme.name ) ||
				this.state.selectedThemeSlug ||
				this.getCurrentThemeName()
			);
		}

		/**
		 * Number of detected Elementor header and footer templates.
		 *
		 * Only published templates count: a draft is not shown on the site,
		 * so switching theme does not take it away.
		 *
		 * @return {number} Published headers plus footers.
		 */
		getElementorTemplateCount() {
			const isLive = ( template ) =>
				! template.status || template.status === 'publish';
			return (
				this.getTemplatesFor( 'header' ).filter( isLive ).length +
				this.getTemplatesFor( 'footer' ).filter( isLive ).length
			);
		}

		/**
		 * Whether the run swaps a classic theme, which can display Elementor
		 * headers and footers, for a block theme, which cannot.
		 *
		 * @return {boolean} True when Elementor headers/footers stop rendering.
		 */
		willHideElementorTemplates() {
			if ( ! this.willChangeTheme() || this.isCurrentThemeBlock() ) {
				return false;
			}
			const selectedTheme = this.getSelectedTheme();
			if ( selectedTheme && selectedTheme.isBlockTheme === false ) {
				return false;
			}
			return this.getElementorTemplateCount() > 0;
		}

		/**
		 * Warning for headers or footers left unconverted while the run
		 * switches to a theme that will not display them.
		 *
		 * @return {?Element} Alert element, or null when nothing is left out.
		 */
		renderUnconvertedTemplatesWarning() {
			if ( ! this.willHideElementorTemplates() ) {
				return null;
			}

			const headersLeft =
				this.getTemplatesFor( 'header' ).length > 0 &&
				this.state.selectedHeaderIds.size === 0;
			const footersLeft =
				this.getTemplatesFor( 'footer' ).length > 0 &&
				this.state.selectedFooterIds.size === 0;
			const noneSelected =
				this.state.selectedHeaderIds.size === 0 &&
				this.state.selectedFooterIds.size === 0;
			const themeName = this.getTargetThemeName();

			if ( noneSelected ) {
				return createElement(
					'div',
					'blockshift-alert blockshift-alert-error blockshift-theme-templates-warning',
					formatString(
						this.strings.partsNoneThemeWarning ||
							'No headers or footers are selected, but this run switches the whole site to %s. Your Elementor headers and footers will disappear from every page and post, and the new theme’s own header and footer will be shown instead. Select them to convert them, or go back and keep your current theme.',
						themeName
					)
				);
			}

			if ( headersLeft || footersLeft ) {
				const message = headersLeft
					? this.strings.partsNoHeaderWarning ||
					  'No headers are selected, but this run switches the whole site to %s. Your Elementor headers will disappear from every page and post.'
					: this.strings.partsNoFooterWarning ||
					  'No footers are selected, but this run switches the whole site to %s. Your Elementor footers will disappear from every page and post.';
				return createElement(
					'div',
					'blockshift-alert blockshift-alert-warning blockshift-theme-templates-warning',
					formatString( message, themeName )
				);
			}

			return null;
		}

		shouldCopyCss() {
			if ( ! this.willChangeTheme() ) {
				return false;
			}

			if ( this.state.mode === 'auto' ) {
				return true;
			}

			return !! this.state.copyCustomCss;
		}

		getSelectedTheme() {
			const slug =
				this.state.selectedThemeSlug || this.getCurrentThemeSlug();
			const installed = Array.isArray( this.themes.installedBlockThemes )
				? this.themes.installedBlockThemes
				: [];
			const suggested = Array.isArray( this.themes.suggestedCoreThemes )
				? this.themes.suggestedCoreThemes
				: [];

			return (
				installed.find( ( theme ) => theme.slug === slug ) ||
				suggested.find( ( theme ) => theme.slug === slug ) ||
				null
			);
		}

		toggleTemplateSelection( type, id, checked ) {
			const templateId = Number( id );
			const set =
				type === 'header'
					? this.state.selectedHeaderIds
					: this.state.selectedFooterIds;
			if ( checked ) {
				set.add( templateId );
			} else {
				set.delete( templateId );
			}
			this.ensureDefaultTemplate( type );
			this.clearNotice();
			this.render();
		}

		setDefaultTemplate( type, id ) {
			const key =
				type === 'header' ? 'defaultHeaderId' : 'defaultFooterId';
			const set =
				type === 'header'
					? this.state.selectedHeaderIds
					: this.state.selectedFooterIds;
			const templateId = Number( id );
			if ( ! set.has( templateId ) ) {
				return;
			}
			if ( this.state[ key ] !== templateId ) {
				this.state[ key ] = templateId;
				this.clearNotice();
				this.render();
			}
		}

		getSelectedTemplateIds( type ) {
			if ( ! this.userCanManageTemplateParts ) {
				return [];
			}
			const set =
				type === 'header'
					? this.state.selectedHeaderIds
					: this.state.selectedFooterIds;
			return Array.from( set.values() );
		}

		getSelectedTemplates( type ) {
			const set =
				type === 'header'
					? this.state.selectedHeaderIds
					: this.state.selectedFooterIds;
			return this.getTemplatesFor( type ).filter( ( template ) =>
				set.has( template.id )
			);
		}

		hasAnySelection() {
			if ( this.state.mode === 'auto' ) {
				return true;
			}
			return (
				this.state.selectedPageIds.size > 0 ||
				this.state.selectedHeaderIds.size > 0 ||
				this.state.selectedFooterIds.size > 0
			);
		}

		formatResultType( type ) {
			if ( ! type ) {
				return '';
			}
			const normalized = String( type );
			return normalized.charAt( 0 ).toUpperCase() + normalized.slice( 1 );
		}

		formatResultRole( role ) {
			if ( ! role ) {
				return '';
			}
			return role
				.split( '_' )
				.filter( Boolean )
				.map(
					( part ) => part.charAt( 0 ).toUpperCase() + part.slice( 1 )
				)
				.join( ' ' );
		}

		getStepSequence() {
			if ( this.state.job && this.state.currentStep === 'progress' ) {
				return [ 'progress' ];
			}

			const steps = [ 'mode' ];
			if ( this.userCanSwitchTheme ) {
				steps.push( 'theme' );
			}
			if ( this.state.mode === 'custom' ) {
				if ( this.userCanManageTemplateParts ) {
					steps.push( 'templates' );
				}
				steps.push( 'select' );
			}
			if ( this.shouldShowConflictStep() ) {
				steps.push( 'conflicts' );
			}
			steps.push( 'review' );
			steps.push( 'progress' );
			return steps;
		}

		shouldShowConflictStep() {
			const selected = this.getSelectedPages();
			if ( ! selected.length ) {
				return false;
			}
			return selected.some( ( page ) => page.hasConflict );
		}

		getStepTitle( step ) {
			switch ( step ) {
				case 'mode':
					return this.strings.modeTitle || 'Choose Mode';
				case 'theme':
					return this.strings.themeStepTitle || 'Theme compatibility';
				case 'select': {
					const summary = formatString(
						this.strings.selectionSummary ||
							'%1$d selected / %2$d total',
						this.state.selectedPageIds.size,
						this.pages.length
					);
					return (
						( this.strings.selectPagesTitle || 'Select Pages' ) +
						' (' +
						summary +
						')'
					);
				}
				case 'templates':
					return (
						this.strings.headerFooterStepTitle ||
						'Header & Footer Templates'
					);
				case 'conflicts':
					return this.strings.conflictsTitle || 'Resolve Conflicts';
				case 'review':
					return this.strings.reviewTitle || 'Review & Confirm';
				case 'progress':
					return this.strings.progressTitle || 'Progress & Results';
				default:
					return '';
			}
		}

		setNotice( type, message ) {
			if ( ! message ) {
				this.state.notice = null;
			} else {
				this.state.notice = { type: type || 'info', message };
			}
			this.render();
		}

		clearNotice() {
			this.state.notice = null;
		}

		goToStep( step ) {
			this.state.currentStep = step;
			this.render();
		}

		goToNext() {
			const steps = this.getStepSequence();
			const index = steps.indexOf( this.state.currentStep );
			if ( index > -1 && index < steps.length - 1 ) {
				this.state.currentStep = steps[ index + 1 ];
				this.render();
			}
		}

		goToPrevious() {
			const steps = this.getStepSequence();
			const index = steps.indexOf( this.state.currentStep );
			if ( index > 0 ) {
				this.state.currentStep = steps[ index - 1 ];
				this.render();
			}
		}

		getSelectedPages() {
			const ids = this.state.selectedPageIds;
			return this.pages.filter( ( page ) => ids.has( page.id ) );
		}

		isPageSelected( id ) {
			return this.state.selectedPageIds.has( id );
		}

		togglePageSelection( id, checked ) {
			if ( checked ) {
				this.state.selectedPageIds.add( id );
			} else {
				this.state.selectedPageIds.delete( id );
			}
			this.clearNotice();
			this.render();
		}

		shouldShowSkipConvertedOption() {
			if ( this.state.mode === 'custom' ) {
				return false;
			}
			if ( ! this.state.selectedPageIds.size ) {
				return false;
			}
			if ( this.state.selectedPageIds.size === this.pages.length ) {
				return true;
			}
			return this.getSelectedPages().some(
				( page ) => page.conversionStatus === 'converted'
			);
		}

		getConflictCount() {
			return this.getSelectedPages().filter(
				( page ) => page.hasConflict
			).length;
		}

		startPolling() {
			if ( ! this.state.job || ! this.state.job.id ) {
				return;
			}
			this.stopPolling();
			const poll = () => {
				this.request( 'blockshift_poll_job', { jobId: this.state.job.id } )
					.then( ( response ) => {
						if ( response && response.job ) {
							this.state.job = response.job;
							this.render();
							if ( response.job.status === 'completed' ) {
								this.stopPolling();
								this.refreshPages();
							}
						}
					} )
					.catch( ( error ) => {
						this.stopPolling();
						const message =
							( error && error.message ) ||
							this.strings.retryFailed ||
							'Something went wrong.';
						this.setNotice( 'error', message );
					} )
					.finally( () => {
						if (
							this.state.job &&
							this.state.job.status !== 'completed'
						) {
							this.state.pollTimer = window.setTimeout(
								poll,
								2000
							);
						}
					} );
			};
			poll();
		}

		stopPolling() {
			if ( this.state.pollTimer ) {
				window.clearTimeout( this.state.pollTimer );
				this.state.pollTimer = null;
			}
		}

		cancelCurrentJob() {
			if ( ! this.state.job || ! this.state.job.id ) {
				return;
			}

			this.stopPolling();

			this.request( 'blockshift_cancel_job', { jobId: this.state.job.id } )
				.then( ( response ) => {
					// If PHP returns the cancelled job, keep it for display; otherwise clear.
					if ( response && response.job ) {
						this.state.job = response.job;
					} else {
						this.state.job = null;
					}

					this.state.isSubmitting = false;
					this.setNotice(
						'info',
						this.strings.jobCancelled || 'Conversion was cancelled.'
					);
					this.render();
				} )
				.catch( ( error ) => {
					this.state.isSubmitting = false;
					const message =
						( error && error.message ) ||
						this.strings.retryFailed ||
						'Unable to cancel conversion.';
					this.setNotice( 'error', message );
					this.render();
				} );
		}

		request( action, payload ) {
			const formData = new window.FormData();
			formData.append( 'action', action );
			formData.append( 'nonce', this.config.nonce );
			Object.keys( payload || {} ).forEach( ( key ) => {
				const value = payload[ key ];
				if ( Array.isArray( value ) ) {
					value.forEach( ( item ) =>
						formData.append( key + '[]', item )
					);
				} else {
					formData.append( key, value );
				}
			} );

			return window
				.fetch( this.config.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: formData,
				} )
				.then( ( res ) => res.json() )
				.then( ( json ) => {
					if ( ! json || ! json.success ) {
						const message =
							json && json.data && json.data.message
								? json.data.message
								: this.strings.retryFailed || 'Request failed.';
						throw new Error( message );
					}
					return json.data;
				} );
		}

		getThemePayload() {
			if ( ! this.userCanSwitchTheme ) {
				return { changeTheme: 0 };
			}

			const willChange = this.willChangeTheme();
			const payload = {
				changeTheme: willChange ? 1 : 0,
			};

			if ( willChange ) {
				payload.newTheme =
					this.state.selectedThemeSlug || this.getCurrentThemeSlug();
				payload.copyCustomCss = this.shouldCopyCss() ? 1 : 0;
			}

			return payload;
		}

		startConversion() {
			const selected = Array.from( this.state.selectedPageIds );
			const selectedHeaders = this.getSelectedTemplateIds( 'header' );
			const selectedFooters = this.getSelectedTemplateIds( 'footer' );
			if (
				this.state.mode !== 'auto' &&
				! selected.length &&
				! selectedHeaders.length &&
				! selectedFooters.length
			) {
				this.setNotice(
					'error',
					this.strings.noSelectionError ||
						'Select at least one page or template before continuing.'
				);
				return;
			}
			this.clearNotice();
			this.state.isSubmitting = true;
			this.render();

			const payload = {
				mode: this.state.mode,
				pages: selected,
				skipConverted: this.state.skipConverted ? 1 : 0,
				reconvertOutdated: this.state.reconvertOutdated ? 1 : 0,
				conflictPolicy: this.state.conflictPolicy,
			};

			const themePayload = this.getThemePayload();
			Object.assign( payload, themePayload );

			payload.replaceThemeParts = this.shouldReplaceThemeParts() ? 1 : 0;
			payload.headerTemplates = selectedHeaders;
			payload.footerTemplates = selectedFooters;
			payload.defaultHeader = this.userCanManageTemplateParts
				? this.state.defaultHeaderId || 0
				: 0;
			payload.defaultFooter = this.userCanManageTemplateParts
				? this.state.defaultFooterId || 0
				: 0;

			this.request( 'blockshift_start_job', payload )
				.then( ( response ) => {
					if ( response && response.job ) {
						this.state.job = response.job;
						this.state.currentStep = 'progress';
						this.state.lastPayload = payload;
						this.state.isSubmitting = false;
						this.state.resumed = false;
						this.render();
						if ( response.job.status !== 'completed' ) {
							this.startPolling();
						}
					}
				} )
				.catch( ( error ) => {
					this.state.isSubmitting = false;
					const message =
						( error && error.message ) ||
						this.strings.retryFailed ||
						'Conversion could not be started.';
					this.setNotice( 'error', message );
				} )
				.finally( () => {
					this.state.isSubmitting = false;
					this.render();
				} );
		}

		retryConversionForPage( pageId ) {
			const payload = Object.assign( {}, this.state.lastPayload || {} );
			payload.mode = 'custom';
			payload.pages = [ pageId ];
			payload.skipConverted = 0;
			payload.reconvertOutdated = 0;
			payload.conflictPolicy = this.state.job
				? this.state.job.conflictPolicy || 'skip'
				: 'skip';
			delete payload.disabledMeta;
			delete payload.headerTemplates;
			delete payload.footerTemplates;
			delete payload.defaultHeader;
			delete payload.defaultFooter;

			this.state.mode = 'custom';
			this.state.modeSelection = 'custom';
			this.state.selectedPageIds = new Set( [ pageId ] );
			this.state.selectedHeaderIds = new Set();
			this.state.selectedFooterIds = new Set();
			this.state.defaultHeaderId = 0;
			this.state.defaultFooterId = 0;
			this.state.skipConverted = false;
			this.state.currentStep = 'progress';
			this.state.lastPayload = payload;
			this.state.job = null;
			this.render();

			this.state.isSubmitting = true;
			this.request( 'blockshift_start_job', payload )
				.then( ( response ) => {
					if ( response && response.job ) {
						this.state.job = response.job;
						this.state.isSubmitting = false;
						this.render();
						if ( response.job.status !== 'completed' ) {
							this.startPolling();
						}
					}
				} )
				.catch( ( error ) => {
					this.state.isSubmitting = false;
					const message =
						( error && error.message ) ||
						this.strings.retryFailed ||
						'Unable to retry conversion.';
					this.setNotice( 'error', message );
				} );
		}

		refreshPages() {
			this.state.refreshing = true;
			this.request( 'blockshift_pages', {} )
				.then( ( response ) => {
					if ( response && Array.isArray( response.pages ) ) {
						this.pages = response.pages;
					}
					if ( response && response.preflight ) {
						this.config.preflight = response.preflight;
					}
				} )
				.catch( () => {
					// Silent fail; optional refresh.
				} )
				.finally( () => {
					this.state.refreshing = false;
					this.render();
				} );
		}

		resetWizard() {
			this.stopPolling();
			this.state = Object.assign( this.state, {
				currentStep: 'mode',
				isSubmitting: false,
				job: null,
				pollTimer: null,
				lastPayload: null,
				resumed: false,
			} );
			this.resetSelectionForMode( 'auto' );
			this.resetThemeSelection();
			this.clearNotice();
			this.render();
		}

		getStepShortLabel( step ) {
			const map = {
				mode: this.strings.stepLabelMode || 'Mode',
				theme: this.strings.stepLabelTheme || 'Theme',
				select: this.strings.stepLabelSelect || 'Pages',
				templates: this.strings.stepLabelTemplates || 'Templates',
				conflicts: this.strings.stepLabelConflicts || 'Conflicts',
				review: this.strings.stepLabelReview || 'Review',
				progress: this.strings.stepLabelProgress || 'Convert',
			};
			return map[ step ] || step;
		}

		renderHeader() {
			const header = createElement( 'div', 'blockshift-wizard-header' );
			const steps = this.getStepSequence();
			const currentIndex = Math.max(
				0,
				steps.indexOf( this.state.currentStep )
			);

			const stepper = createElement( 'div', 'blockshift-stepper' );
			const svgNS = 'http://www.w3.org/2000/svg';

			steps.forEach( ( step, i ) => {
				let stateClass = '';
				if ( i < currentIndex ) {
					stateClass = ' is-completed';
				} else if ( i === currentIndex ) {
					stateClass = ' is-current';
				}

				const item = createElement(
					'div',
					'blockshift-stepper-item' + stateClass
				);

				const circle = createElement( 'div', 'blockshift-stepper-circle' );
				if ( i < currentIndex ) {
					const checkSvg = document.createElementNS( svgNS, 'svg' );
					checkSvg.setAttribute( 'class', 'blockshift-stepper-check' );
					checkSvg.setAttribute( 'viewBox', '0 0 20 20' );
					checkSvg.setAttribute( 'fill', 'currentColor' );
					checkSvg.setAttribute( 'aria-hidden', 'true' );
					const path = document.createElementNS( svgNS, 'path' );
					path.setAttribute(
						'd',
						'M7.5 13.5 4 10l1.4-1.4 2.1 2.1 5.1-5.1L14 7z'
					);
					checkSvg.appendChild( path );
					circle.appendChild( checkSvg );
				} else {
					circle.textContent = String( i + 1 );
				}

				item.appendChild( circle );
				item.appendChild(
					createElement(
						'span',
						'blockshift-stepper-label',
						this.getStepShortLabel( step )
					)
				);
				stepper.appendChild( item );
			} );

			header.appendChild( stepper );
			return header;
		}

		renderNotice() {
			if ( ! this.state.notice ) {
				return null;
			}
			const className =
				'blockshift-alert blockshift-alert-' + this.state.notice.type;
			return createElement( 'div', className, this.state.notice.message );
		}

		renderIntroStep() {
			const s = this.strings;
			const svgNS = 'http://www.w3.org/2000/svg';
			const makeIcon = function ( pathD ) {
				const svg = document.createElementNS( svgNS, 'svg' );
				svg.setAttribute( 'viewBox', '0 0 24 24' );
				svg.setAttribute( 'fill', 'none' );
				svg.setAttribute( 'stroke', 'currentColor' );
				svg.setAttribute( 'stroke-width', '2' );
				svg.setAttribute( 'stroke-linecap', 'round' );
				svg.setAttribute( 'stroke-linejoin', 'round' );
				svg.setAttribute( 'aria-hidden', 'true' );
				const path = document.createElementNS( svgNS, 'path' );
				path.setAttribute( 'd', pathD );
				svg.appendChild( path );
				return svg;
			};
			const alertIcon =
				'M12 3a9 9 0 100 18 9 9 0 000-18zM12 8v4M12 16h.01';
			const checkIcon = 'M20 6L9 17l-5-5';

			const container = createElement( 'div' );
			container.appendChild(
				createElement(
					'h2',
					'blockshift-wizard-step-title',
					s.introTitle || 'Before you start'
				)
			);
			container.appendChild(
				createElement(
					'p',
					'blockshift-step-description',
					s.introDesc ||
						'This wizard can change how your site looks to visitors. Please read this before you continue.'
				)
			);

			const lead = createElement( 'div', 'blockshift-intro-lead' );
			lead.appendChild(
				makeIcon(
					'M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0zM12 9v4M12 17h.01'
				)
			);
			const leadBody = createElement( 'div' );
			leadBody.appendChild(
				createElement(
					'strong',
					null,
					s.introLeadTitle || 'Test on a staging site first'
				)
			);
			leadBody.appendChild(
				createElement(
					'p',
					null,
					s.introLeadText ||
						'Run the wizard on a staging copy of your site, check the result, and only run it on your live site when you are ready for the final migration. Take a full backup of your files and database before you start.'
				)
			);
			lead.appendChild( leadBody );
			container.appendChild( lead );

			const buildPanel = ( title, items, modifier, iconPath ) => {
				const panel = createElement(
					'div',
					'blockshift-intro-panel blockshift-intro-panel--' + modifier
				);
				panel.appendChild( createElement( 'h3', null, title ) );
				const list = createElement(
					'ul',
					'blockshift-intro-list blockshift-intro-list--' + modifier
				);
				items.forEach( ( item ) => {
					const li = createElement( 'li' );
					li.appendChild( makeIcon( iconPath ) );
					const text = createElement( 'span' );
					if ( item.label ) {
						text.appendChild(
							createElement( 'b', null, item.label )
						);
						text.appendChild( document.createTextNode( ' ' ) );
					}
					text.appendChild( document.createTextNode( item.text ) );
					li.appendChild( text );
					list.appendChild( li );
				} );
				panel.appendChild( list );
				return panel;
			};

			const grid = createElement( 'div', 'blockshift-intro-grid' );
			grid.appendChild(
				buildPanel(
					s.introChangesTitle || 'What can change on your site',
					[
						{
							label: s.introChangeThemeLabel || 'The active theme.',
							text:
								s.introChangeThemeText ||
								'If you pick a different theme in the wizard, it becomes the theme for your whole site as soon as the conversion starts. Every page changes, not only the ones you convert.',
						},
						{
							label:
								s.introChangePartsLabel ||
								'Headers and footers.',
							text:
								s.introChangePartsText ||
								'Block themes do not show Elementor header and footer templates. Any you do not convert stop showing on every page.',
						},
						{
							label: s.introChangeCssLabel || 'Additional CSS.',
							text:
								s.introChangeCssText ||
								"When the theme is switched, the old theme's Additional CSS is copied to the new theme.",
						},
					],
					'risk',
					alertIcon
				)
			);
			grid.appendChild(
				buildPanel(
					s.introSafeTitle || 'What stays as it is',
					[
						{
							text:
								s.introSafePages ||
								'Your Elementor pages are never deleted or edited. Converted pages are saved as new pages.',
						},
						{
							text:
								s.introSafeTheme ||
								'Choosing "Keep current theme" skips the theme switch and the Additional CSS copy.',
						},
						{
							text:
								s.introSafeStart ||
								'Nothing changes until you start the conversion on the last step.',
						},
					],
					'safe',
					checkIcon
				)
			);
			container.appendChild( grid );

			container.appendChild(
				createElement(
					'p',
					'blockshift-intro-question',
					s.introQuestion ||
						'Which site are you running the wizard on?'
				)
			);

			const options = createElement( 'div', 'blockshift-intro-options' );
			options.setAttribute( 'role', 'radiogroup' );
			[
				{
					key: 'staging',
					title: s.introStagingTitle || 'This is a staging site',
					badge: s.introRecommended || 'Recommended',
					description:
						s.introStagingDesc ||
						'A copy of my site that visitors do not see.',
				},
				{
					key: 'production',
					title:
						s.introProductionTitle ||
						'This is a production site and I still want to continue with the migration',
					description:
						s.introProductionDesc ||
						'Visitors see this site. I understand the wizard can change how the whole site looks.',
				},
			].forEach( ( option ) => {
				const label = createElement(
					'label',
					'blockshift-intro-option blockshift-intro-option--' +
						option.key +
						( this.state.siteType === option.key ? ' is-active' : '' )
				);
				const input = document.createElement( 'input' );
				input.type = 'radio';
				input.name = 'blockshift-site-type';
				input.value = option.key;
				input.checked = this.state.siteType === option.key;
				input.addEventListener( 'change', () => {
					this.state.siteType = option.key;
					this.render();
					const checked = this.root.querySelector(
						'input[name="blockshift-site-type"]:checked'
					);
					if ( checked ) {
						checked.focus();
					}
				} );
				label.appendChild( input );
				const body = createElement( 'span' );
				const title = createElement(
					'span',
					'blockshift-intro-option-title',
					option.title
				);
				if ( option.badge ) {
					title.appendChild(
						createElement(
							'span',
							'blockshift-intro-badge',
							option.badge
						)
					);
				}
				body.appendChild( title );
				body.appendChild(
					createElement(
						'span',
						'blockshift-intro-option-desc',
						option.description
					)
				);
				label.appendChild( body );
				options.appendChild( label );
			} );
			container.appendChild( options );

			if ( this.state.siteType === 'production' ) {
				container.appendChild(
					createElement(
						'div',
						'blockshift-alert blockshift-alert-error blockshift-intro-production-note',
						s.introProductionNote ||
							'You are about to run the wizard on a live site. Take a full backup first. If you switch theme, visitors see the change straight away. To leave the theme as it is, choose "Keep current theme" on the theme step.'
					)
				);
			}

			const buttons = createElement( 'div', 'blockshift-wizard-buttons' );
			buttons.appendChild(
				createElement(
					'span',
					'blockshift-intro-hint',
					this.state.siteType
						? ''
						: s.introHint || 'Choose an option to continue.'
				)
			);
			const startBtn = createButton(
				s.introStart || 'Start the wizard',
				'button button-primary'
			);
			startBtn.disabled = ! this.state.siteType;
			startBtn.addEventListener( 'click', () => {
				this.goToStep( 'mode' );
			} );
			buttons.appendChild( startBtn );
			container.appendChild( buttons );

			return container;
		}

		renderModeStep() {
			const container = createElement( 'div' );
			container.appendChild(
				createElement(
					'h2',
					'blockshift-wizard-step-title',
					this.strings.modeTitle || 'Choose Mode'
				)
			);

			const grid = createElement( 'div', 'blockshift-mode-grid' );
			const modes = [
				{
					key: 'auto',
					title:
						this.strings.modeAutoTitle ||
						'Convert all pages automatically',
					description: this.strings.modeAutoDesc || '',
				},
				{
					key: 'custom',
					title:
						this.strings.modeCustomTitle || 'Choose specific pages',
					description: this.strings.modeCustomDesc || '',
				},
			];

			const preflight = this.config.preflight || {};
			const svgNS = 'http://www.w3.org/2000/svg';

			const makeIcon = function ( pathD ) {
				const wrap = createElement( 'div', 'blockshift-mode-card-icon' );
				const svg = document.createElementNS( svgNS, 'svg' );
				svg.setAttribute( 'viewBox', '0 0 24 24' );
				svg.setAttribute( 'fill', 'none' );
				svg.setAttribute( 'stroke', 'currentColor' );
				svg.setAttribute( 'stroke-width', '2' );
				svg.setAttribute( 'stroke-linecap', 'round' );
				svg.setAttribute( 'stroke-linejoin', 'round' );
				svg.setAttribute( 'aria-hidden', 'true' );
				const path = document.createElementNS( svgNS, 'path' );
				path.setAttribute( 'd', pathD );
				svg.appendChild( path );
				wrap.appendChild( svg );
				return wrap;
			};

			modes.forEach( ( mode ) => {
				const card = createElement(
					'label',
					'blockshift-mode-card' +
						( this.state.modeSelection === mode.key
							? ' is-active'
							: '' )
				);
				const input = document.createElement( 'input' );
				input.type = 'radio';
				input.name = 'blockshift-mode';
				input.value = mode.key;
				input.checked = this.state.modeSelection === mode.key;
				input.className = 'screen-reader-text';
				input.addEventListener( 'change', () => {
					this.state.modeSelection = mode.key;
					if ( mode.key === 'auto' ) {
						this.state.skipConverted = true;
					}
					this.render();
				} );
				card.appendChild( input );

				// Icon
				const iconPath =
					mode.key === 'auto'
						? 'M13 2L3 14h7l-1 8 10-12h-7l1-8z'
						: 'M12 20h9M16.5 3.5a2.12 2.12 0 113 3L7 19l-4 1 1-4 12.5-12.5z';
				card.appendChild( makeIcon( iconPath ) );

				const subtextKey =
					mode.key === 'auto'
						? 'modeAutoSubtext'
						: 'modeCustomSubtext';
				const subtext = this.strings[ subtextKey ];
				if ( subtext ) {
					card.appendChild(
						createElement( 'p', 'blockshift-mode-subtext', subtext )
					);
				}

				const title = createElement( 'h3', null, mode.title );
				card.appendChild( title );
				if ( mode.description ) {
					card.appendChild(
						createElement( 'p', null, mode.description )
					);
				}

				if ( preflight.eligibleCount !== undefined ) {
					// Both modes cover pages and header/footer templates; the
					// manual mode can pick any of them, converted or not.
					const templates = [
						countLabel( preflight.headersCount, 'header', 'headers' ),
						countLabel( preflight.footersCount, 'footer', 'footers' ),
					].join( ' · ' );
					const contextLine =
						mode.key === 'auto'
							? countLabel(
									preflight.eligibleCount,
									'eligible page',
									'eligible pages'
							  ) +
							  ' · ' +
							  templates
							: countLabel(
									( preflight.eligibleCount || 0 ) +
										( preflight.convertedCount || 0 ),
									'page',
									'pages'
							  ) +
							  ' · ' +
							  templates +
							  ' available to select';
					card.appendChild(
						createElement(
							'small',
							'blockshift-mode-context-line',
							contextLine
						)
					);
				}
				grid.appendChild( card );
			} );

			container.appendChild( grid );

			const buttons = createElement( 'div', 'blockshift-wizard-buttons' );
			const continueBtn = createButton(
				this.strings.continue || 'Continue',
				'button button-primary'
			);
			continueBtn.addEventListener( 'click', () => {
				this.resetSelectionForMode( this.state.modeSelection );
				this.goToNext();
			} );
			buttons.appendChild( continueBtn );
			container.appendChild( buttons );

			return container;
		}

		getJobWarnings() {
			if (
				! this.state.job ||
				! Array.isArray( this.state.job.warnings )
			) {
				return [];
			}
			return this.state.job.warnings;
		}

		getThemeWarnings() {
			return this.getJobWarnings().filter( ( warning ) => {
				return (
					warning &&
					typeof warning.code === 'string' &&
					warning.code.indexOf( 'theme_' ) === 0
				);
			} );
		}

		renderThemeWarnings() {
			const warnings = this.getThemeWarnings();
			if ( ! warnings.length ) {
				return null;
			}

			const wrapper = createElement( 'div', 'blockshift-theme-warning-list' );
			warnings.forEach( ( warning ) => {
				const message =
					warning.message ||
					this.strings.themeWarningInline ||
					'Theme step failed — conversion continued using current theme. Update WordPress to use this theme.';
				const details = warning.details ? ' ' + warning.details : '';
				wrapper.appendChild(
					createElement(
						'div',
						'blockshift-alert blockshift-alert-warning',
						message + details
					)
				);
			} );
			return wrapper;
		}

		selectTheme( slug ) {
			this.state.selectedThemeSlug = slug;
			this.state.changeTheme = slug !== this.getCurrentThemeSlug();
			if ( this.state.mode === 'auto' && this.state.changeTheme ) {
				this.state.copyCustomCss = true;
			}
			this.clearNotice();
			this.render();
		}

		renderThemeCard( theme ) {
			const isSelected =
				( this.state.selectedThemeSlug ||
					this.getCurrentThemeSlug() ) === theme.slug;
			const isActive =
				!! theme.isActive || theme.slug === this.getCurrentThemeSlug();
			const isInstalled = theme.isInstalled !== false;
			const cardClass =
				'blockshift-theme-browser-card' +
				( isSelected ? ' is-selected' : '' ) +
				( isActive ? ' blockshift-theme-card--current' : '' );
			const card = createElement( 'article', cardClass );

			const preview = createElement( 'div', 'blockshift-theme-card-preview' );
			if ( theme.screenshot ) {
				const image = document.createElement( 'img' );
				image.src = theme.screenshot;
				image.alt = theme.name || theme.slug;
				preview.appendChild( image );
			} else {
				preview.appendChild(
					createElement(
						'div',
						'blockshift-theme-card-no-preview',
						theme.name || theme.slug
					)
				);
			}

			const actions = createElement( 'div', 'blockshift-theme-card-actions' );
			let buttonLabel;
			if ( isActive ) {
				buttonLabel = this.strings.themeActionActive || 'Active';
			} else if ( isInstalled ) {
				buttonLabel =
					this.strings.themeActionUseTheme || 'Use this theme';
			} else {
				buttonLabel = this.strings.themeActionInstall || 'Install';
			}
			const buttonClass =
				'button button-primary' + ( isActive ? ' disabled' : '' );
			const actionButton = createButton( buttonLabel, buttonClass );
			actionButton.disabled = isActive;
			actionButton.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				if ( ! isActive ) {
					this.selectTheme( theme.slug );
				}
			} );
			actions.appendChild( actionButton );
			preview.appendChild( actions );
			card.appendChild( preview );

			const body = createElement( 'div', 'blockshift-theme-card-body' );
			const titleRow = createElement(
				'div',
				'blockshift-theme-card-title-row'
			);
			titleRow.appendChild(
				createElement(
					'h3',
					'blockshift-theme-card-title',
					theme.name || theme.slug
				)
			);

			let statusText;
			if ( isActive ) {
				statusText = this.strings.themeActiveLabel || 'Active';
			} else if ( isInstalled ) {
				statusText = this.strings.themeStatusInstalled || 'Installed';
			} else {
				statusText =
					this.strings.themeStatusNotInstalled || 'Not installed';
			}
			titleRow.appendChild(
				createElement( 'span', 'blockshift-theme-status-pill', statusText )
			);
			body.appendChild( titleRow );

			const labels = createElement( 'div', 'blockshift-theme-card-labels' );
			labels.appendChild(
				createElement(
					'span',
					'blockshift-theme-chip',
					theme.isBlockTheme
						? this.strings.themeBlockLabel || 'Block theme'
						: this.strings.themeClassicLabel || 'Classic theme'
				)
			);
			if ( isSelected && ! isActive ) {
				labels.appendChild(
					createElement(
						'span',
						'blockshift-theme-chip blockshift-theme-chip-selected',
						this.strings.themeSelected || 'Selected'
					)
				);
			}
			body.appendChild( labels );

			const selector = document.createElement( 'input' );
			selector.type = 'radio';
			selector.name = 'blockshift-theme-choice';
			selector.value = theme.slug;
			selector.checked = isSelected;
			selector.className = 'screen-reader-text';
			selector.addEventListener( 'change', () =>
				this.selectTheme( theme.slug )
			);
			body.appendChild( selector );

			card.addEventListener( 'click', ( event ) => {
				if (
					event.target.tagName &&
					event.target.tagName.toLowerCase() === 'button'
				) {
					return;
				}
				this.selectTheme( theme.slug );
			} );

			card.appendChild( body );

			return card;
		}

		renderThemeStep() {
			const container = createElement( 'div' );
			container.appendChild(
				createElement(
					'h2',
					'blockshift-wizard-step-title',
					this.strings.themeStepTitle || 'Theme compatibility'
				)
			);
			if ( this.strings.themeStepDesc ) {
				container.appendChild(
					createElement(
						'p',
						'blockshift-step-description',
						this.strings.themeStepDesc
					)
				);
			}

			const warningList = this.renderThemeWarnings();
			if ( warningList ) {
				container.appendChild( warningList );
			}

			if ( this.strings.themeCompatibilityNote ) {
				container.appendChild(
					createElement(
						'p',
						'blockshift-step-description',
						this.strings.themeCompatibilityNote
					)
				);
			}

			const browser = createElement( 'div', 'blockshift-theme-browser-grid' );
			const currentTheme = {
				slug: this.getCurrentThemeSlug(),
				name: this.getCurrentThemeName(),
				isActive: true,
				isInstalled: true,
				isBlockTheme: this.isCurrentThemeBlock(),
				screenshot:
					this.themes.currentTheme &&
					this.themes.currentTheme.screenshot
						? this.themes.currentTheme.screenshot
						: '',
			};
			browser.appendChild( this.renderThemeCard( currentTheme ) );

			const installed = Array.isArray( this.themes.installedBlockThemes )
				? this.themes.installedBlockThemes
				: [];
			const suggested = Array.isArray( this.themes.suggestedCoreThemes )
				? this.themes.suggestedCoreThemes
				: [];

			installed
				.filter( ( theme ) => theme.slug !== currentTheme.slug )
				.forEach( ( theme ) => {
					browser.appendChild( this.renderThemeCard( theme ) );
				} );

			suggested.forEach( ( theme ) => {
				browser.appendChild( this.renderThemeCard( theme ) );
			} );

			container.appendChild( browser );

			if ( this.willChangeTheme() ) {
				container.appendChild(
					createElement(
						'div',
						'blockshift-alert blockshift-alert-warning blockshift-theme-change-warning',
						formatString(
							this.strings.themeChangeWarning ||
								'Switching themes is a site-wide change: %s becomes the active theme for every page and post on your site as soon as the conversion starts, before any page is converted. Test on a staging site first when possible. Elementor also clears its cached CSS for every page when the theme changes.',
							this.getTargetThemeName()
						)
					)
				);
			}

			if ( this.willHideElementorTemplates() ) {
				container.appendChild(
					createElement(
						'div',
						'blockshift-alert blockshift-alert-warning blockshift-theme-templates-warning',
						formatString(
							this.strings.themePartsWarning ||
								'Your site uses %d Elementor header and footer templates. Block themes do not display them, so any you do not convert will stop showing on every page of your site, including pages you do not convert.',
							this.getElementorTemplateCount()
						)
					)
				);
			}

			const selectedTheme = this.getSelectedTheme();
			const selectedName =
				( selectedTheme && selectedTheme.name ) ||
				this.getCurrentThemeName();
			const selectedSummary = this.willChangeTheme()
				? formatString(
						this.strings.themeSelectedSummary || 'Selected: %s',
						selectedName
				  )
				: formatString(
						this.strings.themeUsingCurrentSummary ||
							'Using current theme: %s',
						this.getCurrentThemeName()
				  );
			container.appendChild(
				createElement(
					'p',
					'blockshift-theme-selected-summary',
					selectedSummary
				)
			);

			const cssPanel = createElement(
				'div',
				'blockshift-theme-options-panel'
			);
			if ( this.willChangeTheme() && this.state.mode === 'custom' ) {
				const cssWrapper = document.createElement( 'label' );
				cssWrapper.className = 'blockshift-inline-toggle';
				const checkbox = document.createElement( 'input' );
				checkbox.type = 'checkbox';
				checkbox.checked = this.state.copyCustomCss;
				checkbox.addEventListener( 'change', () => {
					this.state.copyCustomCss = checkbox.checked;
					this.render();
				} );
				cssWrapper.appendChild( checkbox );
				cssWrapper.appendChild(
					createElement(
						'span',
						null,
						this.strings.copyAdditionalCss ||
							'Copy Additional CSS from the current theme'
					)
				);
				cssPanel.appendChild( cssWrapper );
			} else if ( this.willChangeTheme() && this.state.mode === 'auto' ) {
				cssPanel.appendChild(
					createElement(
						'p',
						'blockshift-step-description',
						this.strings.copyAdditionalCss ||
							'Copy Additional CSS from the current theme'
					)
				);
			}
			if ( cssPanel.childNodes.length ) {
				container.appendChild( cssPanel );
			}

			const buttons = createElement( 'div', 'blockshift-wizard-buttons' );
			const backBtn = createButton(
				this.strings.back || 'Back',
				'button button-secondary'
			);
			backBtn.addEventListener( 'click', () => this.goToPrevious() );
			buttons.appendChild( backBtn );

			const continueBtn = createButton(
				this.strings.continue || 'Continue',
				'button button-primary'
			);
			continueBtn.addEventListener( 'click', () => this.goToNext() );
			buttons.appendChild( continueBtn );
			container.appendChild( buttons );

			return container;
		}

		renderSelectStep() {
			const container = createElement( 'div' );
			container.appendChild(
				createElement(
					'h2',
					'blockshift-wizard-step-title',
					this.strings.selectPagesTitle || 'Select Pages'
				)
			);

			if ( ! this.pages.length ) {
				container.appendChild(
					createElement(
						'p',
						null,
						this.strings.noPagesFound || 'No Elementor pages found.'
					)
				);
				return container;
			}

			const toolbar = createElement( 'div', 'blockshift-select-toolbar' );

			const searchInput = document.createElement( 'input' );
			searchInput.type = 'text';
			searchInput.className = 'regular-text';
			searchInput.placeholder =
				this.strings.searchPlaceholder || 'Search by title\u2026';
			searchInput.value = this.state.searchQuery || '';
			searchInput.addEventListener( 'input', () => {
				this.state.searchQuery = searchInput.value;
				this.state.tablePage = 1;
				this.render();
			} );
			toolbar.appendChild( searchInput );

			const filterSelect = document.createElement( 'select' );
			const filterOptions = [
				{ value: 'all', label: this.strings.filterAll || 'All' },
				{
					value: 'eligible',
					label: this.strings.filterEligible || 'Eligible',
				},
				{
					value: 'not_converted',
					label: this.strings.filterUnconverted || 'Unconverted',
				},
				{
					value: 'converted',
					label: this.strings.filterConverted || 'Converted',
				},
				{
					value: 'failed',
					label: this.strings.filterFailed || 'Failed',
				},
			];
			filterOptions.forEach( function ( opt ) {
				const option = document.createElement( 'option' );
				option.value = opt.value;
				option.textContent = opt.label;
				filterSelect.appendChild( option );
			} );
			filterSelect.value = this.state.filterStatus || 'all';
			filterSelect.addEventListener( 'change', () => {
				this.state.filterStatus = filterSelect.value;
				this.state.tablePage = 1;
				this.render();
			} );
			toolbar.appendChild( filterSelect );

			const bulkActions = createElement(
				'div',
				'blockshift-select-bulk-actions'
			);
			const selectedCount = this.state.selectedPageIds.size;
			if ( selectedCount > 0 ) {
				bulkActions.appendChild(
					createElement(
						'span',
						'blockshift-selection-chip',
						formatString(
							this.strings.selectionChip || '%1$d selected',
							selectedCount
						)
					)
				);
			}
			const selectEligibleLink = document.createElement( 'a' );
			selectEligibleLink.href = '#';
			selectEligibleLink.textContent =
				this.strings.selectAllEligible || 'Select all eligible';
			selectEligibleLink.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				this.pages.forEach( ( page ) => {
					if ( page.conversionStatus !== 'converted' ) {
						this.state.selectedPageIds.add( page.id );
					}
				} );
				this.render();
			} );
			bulkActions.appendChild( selectEligibleLink );

			const clearLink = document.createElement( 'a' );
			clearLink.href = '#';
			clearLink.textContent =
				this.strings.clearSelection || 'Clear selection';
			clearLink.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				this.state.selectedPageIds = new Set();
				this.render();
			} );
			bulkActions.appendChild( clearLink );
			toolbar.appendChild( bulkActions );
			container.appendChild( toolbar );

			if ( this.postTypes.length > 1 ) {
				const masterRow = createElement(
					'div',
					'blockshift-master-select-row'
				);
				const masterLabel = document.createElement( 'label' );
				masterLabel.className = 'blockshift-master-select-label';
				const masterCheckbox = document.createElement( 'input' );
				masterCheckbox.type = 'checkbox';
				masterCheckbox.className = 'blockshift-master-select-checkbox';
				const allPageIds = this.pages.map( ( p ) => p.id );
				masterCheckbox.checked =
					allPageIds.length > 0 &&
					allPageIds.every( ( id ) =>
						this.state.selectedPageIds.has( id )
					);
				masterCheckbox.addEventListener( 'change', () => {
					if ( masterCheckbox.checked ) {
						this.pages.forEach( ( p ) => {
							this.state.selectedPageIds.add( p.id );
						} );
					} else {
						this.state.selectedPageIds = new Set();
					}
					this.render();
				} );
				masterLabel.appendChild( masterCheckbox );
				masterLabel.appendChild(
					createElement(
						'span',
						null,
						this.strings.selectAllAcrossTypes ||
							'Select all across all types'
					)
				);
				masterRow.appendChild( masterLabel );
				container.appendChild( masterRow );

				const tabStrip = createElement( 'div', 'blockshift-tab-strip' );
				const tabCountTpl = this.strings.tabCountLabel || '%1$s (%2$d)';
				this.postTypes.forEach( ( pt ) => {
					const tab = document.createElement( 'button' );
					tab.type = 'button';
					tab.className =
						'blockshift-tab' +
						( this.state.activeTab === pt.slug
							? ' is-active'
							: '' );
					tab.textContent = formatString(
						tabCountTpl,
						pt.label,
						pt.count
					);
					tab.addEventListener( 'click', () => {
						if ( this.state.activeTab === pt.slug ) {
							return;
						}
						this.state.activeTab = pt.slug;
						this.state.tablePage = 1;
						this.render();
					} );
					tabStrip.appendChild( tab );
				} );
				container.appendChild( tabStrip );
			}

			const tableWrapper = createElement( 'div', 'blockshift-table-wrapper' );
			const table = createElement(
				'table',
				'blockshift-wizard-table widefat fixed striped'
			);
			const thead = document.createElement( 'thead' );
			const headRow = document.createElement( 'tr' );

			const selectAllTh = document.createElement( 'th' );
			const selectAllCheckbox = document.createElement( 'input' );
			selectAllCheckbox.type = 'checkbox';
			const visiblePages = this.getVisiblePages();
			const allVisibleSelected = visiblePages.every( ( page ) =>
				this.state.selectedPageIds.has( page.id )
			);
			selectAllCheckbox.checked =
				visiblePages.length > 0 && allVisibleSelected;
			selectAllCheckbox.addEventListener( 'change', () => {
				visiblePages.forEach( ( page ) => {
					if ( selectAllCheckbox.checked ) {
						this.state.selectedPageIds.add( page.id );
					} else {
						this.state.selectedPageIds.delete( page.id );
					}
				} );
				this.render();
			} );
			selectAllTh.appendChild( selectAllCheckbox );
			headRow.appendChild( selectAllTh );

			const columns = [
				this.strings.tableTitle || 'Title',
				this.strings.tableStatus || 'Status',
				this.strings.tableConversionStatus || 'Conversion status',
				this.strings.tableLastConverted || 'Last converted',
				this.strings.tableCompatibility || 'Compatibility',
			];
			columns.forEach( ( col ) => {
				const th = document.createElement( 'th' );
				th.textContent = col;
				headRow.appendChild( th );
			} );

			thead.appendChild( headRow );
			table.appendChild( thead );

			const tbody = document.createElement( 'tbody' );
			visiblePages.forEach( ( page ) => {
				const tr = document.createElement( 'tr' );

				const selectTd = document.createElement( 'td' );
				const checkbox = document.createElement( 'input' );
				checkbox.type = 'checkbox';
				checkbox.checked = this.state.selectedPageIds.has( page.id );
				checkbox.addEventListener( 'change', () => {
					this.togglePageSelection( page.id, checkbox.checked );
				} );
				selectTd.appendChild( checkbox );
				tr.appendChild( selectTd );

				const titleTd = document.createElement( 'td' );
				titleTd.textContent = page.title;
				tr.appendChild( titleTd );

				const statusTd = document.createElement( 'td' );
				statusTd.textContent = page.status;
				tr.appendChild( statusTd );

				const conversionTd = document.createElement( 'td' );
				const badgeInfo =
					STATUS_BADGES[ page.conversionStatus ] ||
					STATUS_BADGES.not_converted;
				const badge = createElement(
					'span',
					'blockshift-status-badge ' +
						( badgeInfo ? badgeInfo.className : '' )
				);
				badge.textContent = this.getPageStatusLabel(
					page.conversionStatus
				);
				conversionTd.appendChild( badge );
				tr.appendChild( conversionTd );

				const lastTd = document.createElement( 'td' );
				lastTd.textContent = page.lastConverted || '—';
				if ( page.isOutdated ) {
					lastTd.textContent +=
						' · ' + ( this.strings.outdatedBadge || 'Older version' );
				}
				tr.appendChild( lastTd );

				const compatTd = document.createElement( 'td' );
				compatTd.className = 'blockshift-compat-cell';
				const warnings = page.warnings || {};
				const unsupported = warnings.unsupportedWidgets || {};
				const unsupTypes = Object.keys( unsupported );
				const hasAnyWarning =
					unsupTypes.length > 0 ||
					warnings.hasDynamic ||
					warnings.hasAnimation;
				if ( hasAnyWarning ) {
					const trigger = document.createElement( 'button' );
					trigger.type = 'button';
					trigger.className = 'blockshift-compat-trigger';
					trigger.setAttribute(
						'aria-label',
						this.strings.compatShowDetails ||
							'Show compatibility details'
					);
					if ( unsupTypes.length > 0 ) {
						const totalCount = Object.values( unsupported ).reduce(
							( s, n ) => s + n,
							0
						);
						const unsupportedBadge = createElement(
							'span',
							'blockshift-warn-badge blockshift-warn-badge--unsupported'
						);
						unsupportedBadge.textContent = '⚠ ' + totalCount;
						trigger.appendChild( unsupportedBadge );
					}
					if ( warnings.hasDynamic ) {
						const dynamicBadge = createElement(
							'span',
							'blockshift-warn-badge blockshift-warn-badge--dynamic'
						);
						dynamicBadge.textContent = '◎';
						trigger.appendChild( dynamicBadge );
					}
					if ( warnings.hasAnimation ) {
						const animationBadge = createElement(
							'span',
							'blockshift-warn-badge blockshift-warn-badge--animation'
						);
						animationBadge.textContent = '✶';
						trigger.appendChild( animationBadge );
					}
					trigger.addEventListener( 'click', ( e ) => {
						e.stopPropagation();
						if (
							this._activePopover &&
							this._popoverTrigger === trigger
						) {
							this.closeWarningPopover();
						} else {
							this.openWarningPopover( trigger, page );
						}
					} );
					compatTd.appendChild( trigger );
				}
				tr.appendChild( compatTd );

				tbody.appendChild( tr );
			} );

			table.appendChild( tbody );
			tableWrapper.appendChild( table );
			container.appendChild( tableWrapper );

			const pagination = this.renderPagination();
			if ( pagination ) {
				container.appendChild( pagination );
			}

			if ( this.shouldShowSkipConvertedOption() ) {
				const skipWrapper = createElement(
					'div',
					'blockshift-skip-converted-wrapper'
				);
				const skipCheckbox = document.createElement( 'input' );
				skipCheckbox.type = 'checkbox';
				skipCheckbox.checked = this.state.skipConverted;
				skipCheckbox.id = 'blockshift-skip-converted';
				skipCheckbox.addEventListener( 'change', () => {
					this.state.skipConverted = skipCheckbox.checked;
					this.render();
				} );
				const skipLabel = document.createElement( 'label' );
				skipLabel.htmlFor = 'blockshift-skip-converted';
				skipLabel.textContent =
					this.strings.skipConverted ||
					'Skip pages that were already converted';
				skipWrapper.appendChild( skipCheckbox );
				skipWrapper.appendChild( skipLabel );
				container.appendChild( skipWrapper );
			}

			const outdatedCount = this.getSelectedPages().filter(
				( page ) => page.isOutdated
			).length;
			if ( outdatedCount > 0 ) {
				const outdatedWrapper = createElement(
					'div',
					'blockshift-skip-converted-wrapper blockshift-reconvert-outdated-wrapper'
				);
				const outdatedCheckbox = document.createElement( 'input' );
				outdatedCheckbox.type = 'checkbox';
				outdatedCheckbox.checked = this.state.reconvertOutdated;
				outdatedCheckbox.id = 'blockshift-reconvert-outdated';
				outdatedCheckbox.addEventListener( 'change', () => {
					this.state.reconvertOutdated = outdatedCheckbox.checked;
					this.render();
				} );
				const outdatedLabel = document.createElement( 'label' );
				outdatedLabel.htmlFor = 'blockshift-reconvert-outdated';
				outdatedLabel.textContent = (
					this.strings.reconvertOutdated ||
					'Convert again the %d pages converted by an older version of the plugin'
				).replace( '%d', outdatedCount );
				const outdatedHelp = createElement(
					'p',
					'description',
					this.strings.reconvertOutdatedHelp || ''
				);
				outdatedWrapper.appendChild( outdatedCheckbox );
				outdatedWrapper.appendChild( outdatedLabel );
				outdatedWrapper.appendChild( outdatedHelp );
				container.appendChild( outdatedWrapper );
			}

			const buttons = createElement( 'div', 'blockshift-wizard-buttons' );
			const backBtn = createButton(
				this.strings.back || 'Back',
				'button button-secondary'
			);
			backBtn.addEventListener( 'click', () => this.goToPrevious() );
			buttons.appendChild( backBtn );

			const continueBtn = createButton(
				this.strings.continue || 'Continue',
				'button button-primary'
			);
			continueBtn.disabled = ! this.hasAnySelection();
			continueBtn.addEventListener( 'click', () => {
				if ( ! this.hasAnySelection() ) {
					this.setNotice(
						'error',
						this.strings.noSelectionError ||
							'Select at least one page or template before continuing.'
					);
					return;
				}
				this.clearNotice();
				this.goToNext();
			} );
			buttons.appendChild( continueBtn );
			container.appendChild( buttons );

			return container;
		}

		renderTemplatesGroup( type, label ) {
			const container = createElement( 'div', 'blockshift-template-group' );
			if ( label ) {
				container.appendChild( createElement( 'h3', null, label ) );
			}

			const templates = this.getTemplatesFor( type );
			const selectedSet =
				type === 'header'
					? this.state.selectedHeaderIds
					: this.state.selectedFooterIds;
			const defaultId =
				type === 'header'
					? this.state.defaultHeaderId
					: this.state.defaultFooterId;

			if ( ! templates.length ) {
				const noneMessage =
					type === 'header'
						? this.strings.noHeadersFound ||
						  'No header templates detected.'
						: this.strings.noFootersFound ||
						  'No footer templates detected.';
				container.appendChild(
					createElement( 'p', 'blockshift-step-description', noneMessage )
				);
				return container;
			}

			const tableWrapper = createElement( 'div', 'blockshift-table-wrapper' );
			const table = createElement(
				'table',
				'blockshift-wizard-table widefat fixed striped'
			);
			const thead = document.createElement( 'thead' );
			const headRow = document.createElement( 'tr' );

			const selectTh = document.createElement( 'th' );
			headRow.appendChild( selectTh );

			[
				this.strings.tableTitle || 'Title',
				this.strings.tableStatus || 'Status',
				this.strings.tableLastConverted || 'Last converted',
			].forEach( ( heading ) => {
				const th = document.createElement( 'th' );
				th.textContent = heading;
				headRow.appendChild( th );
			} );

			thead.appendChild( headRow );
			table.appendChild( thead );

			const tbody = document.createElement( 'tbody' );
			templates.forEach( ( template ) => {
				const id = Number( template.id );
				const tr = document.createElement( 'tr' );

				const selectTd = document.createElement( 'td' );
				const checkbox = document.createElement( 'input' );
				checkbox.type = 'checkbox';
				checkbox.checked = selectedSet.has( id );
				checkbox.addEventListener( 'change', () => {
					this.toggleTemplateSelection( type, id, checkbox.checked );
				} );
				selectTd.appendChild( checkbox );
				tr.appendChild( selectTd );

				const titleTd = document.createElement( 'td' );
				const titleWrapper = createElement(
					'div',
					'blockshift-template-title',
					template.title
				);
				titleTd.appendChild( titleWrapper );
				const metaParts = [];
				if ( template.postType ) {
					metaParts.push( template.postType );
				}
				if ( template.sourceLabel ) {
					metaParts.push( template.sourceLabel );
				}
				if ( template.id ) {
					metaParts.push( 'ID ' + template.id );
				}
				if ( template.lastConverted ) {
					metaParts.push( 'Last updated ' + template.lastConverted );
				}
				if ( metaParts.length ) {
					titleTd.appendChild(
						createElement(
							'div',
							'blockshift-template-meta',
							metaParts.join( ' · ' )
						)
					);
				}
				if ( template.isLikelyGlobal ) {
					titleTd.appendChild(
						createElement(
							'span',
							'blockshift-template-flag',
							this.strings.likelyGlobal || 'Likely global'
						)
					);
				}
				tr.appendChild( titleTd );

				const statusTd = document.createElement( 'td' );
				const badgeInfo =
					STATUS_BADGES[ template.conversionStatus ] ||
					STATUS_BADGES.not_converted;
				const badgeLabel = badgeInfo
					? this.strings[ badgeInfo.labelKey ] || badgeInfo.labelKey
					: this.strings.statusUnknown || 'Unknown';
				const badge = createElement(
					'span',
					'blockshift-status-badge ' +
						( badgeInfo ? badgeInfo.className : '' ),
					badgeLabel
				);
				statusTd.appendChild( badge );
				if ( template.lastResultMessage ) {
					statusTd.appendChild(
						createElement(
							'div',
							'blockshift-template-message',
							template.lastResultMessage
						)
					);
				}
				tr.appendChild( statusTd );

				const lastTd = document.createElement( 'td' );
				lastTd.textContent = template.lastConverted || '—';
				tr.appendChild( lastTd );

				tbody.appendChild( tr );
			} );

			table.appendChild( tbody );
			tableWrapper.appendChild( table );
			container.appendChild( tableWrapper );

			const defaultWrapper = createElement(
				'div',
				'blockshift-default-selection'
			);
			const labelText =
				type === 'header'
					? this.strings.defaultHeaderLabel ||
					  'Default header after conversion'
					: this.strings.defaultFooterLabel ||
					  'Default footer after conversion';
			defaultWrapper.appendChild(
				createElement( 'p', 'blockshift-step-description', labelText )
			);

			const options = createElement( 'div', 'blockshift-default-options' );
			const selectedTemplates = templates.filter( ( template ) =>
				selectedSet.has( Number( template.id ) )
			);
			if ( selectedTemplates.length ) {
				selectedTemplates.forEach( ( template ) => {
					const id = Number( template.id );
					const optionLabel = document.createElement( 'label' );
					const input = document.createElement( 'input' );
					input.type = 'radio';
					input.name =
						type === 'header'
							? 'blockshift-default-header'
							: 'blockshift-default-footer';
					input.value = id;
					input.checked = defaultId === id;
					input.addEventListener( 'change', () => {
						this.setDefaultTemplate( type, id );
					} );
					optionLabel.appendChild( input );
					optionLabel.appendChild(
						createElement( 'span', null, template.title )
					);
					options.appendChild( optionLabel );
				} );
			} else {
				const message =
					type === 'header'
						? this.strings.noHeadersSelected ||
						  'No headers selected for conversion.'
						: this.strings.noFootersSelected ||
						  'No footers selected for conversion.';
				options.appendChild(
					createElement( 'p', 'blockshift-step-description', message )
				);
			}

			defaultWrapper.appendChild( options );
			container.appendChild( defaultWrapper );

			return container;
		}

		renderTemplatesStep() {
			const container = createElement( 'div' );
			container.appendChild(
				createElement(
					'h2',
					'blockshift-wizard-step-title',
					this.strings.headerFooterStepTitle ||
						'Header & Footer Templates'
				)
			);

			const headerSection = createElement(
				'div',
				'blockshift-template-section blockshift-template-section--header'
			);
			headerSection.appendChild(
				createElement(
					'p',
					'blockshift-template-section-heading',
					this.strings.headersLabel || 'Headers'
				)
			);
			headerSection.appendChild(
				this.renderTemplatesGroup( 'header', '' )
			);
			container.appendChild( headerSection );

			container.appendChild(
				createElement( 'hr', 'blockshift-template-section-divider' )
			);

			const footerSection = createElement(
				'div',
				'blockshift-template-section blockshift-template-section--footer'
			);
			footerSection.appendChild(
				createElement(
					'p',
					'blockshift-template-section-heading',
					this.strings.footersLabel || 'Footers'
				)
			);
			footerSection.appendChild(
				this.renderTemplatesGroup( 'footer', '' )
			);
			container.appendChild( footerSection );

			if ( this.userCanManageTemplateParts ) {
				const replaceWrapper = createElement(
					'div',
					'blockshift-skip-converted-wrapper blockshift-replace-theme-parts-wrapper'
				);
				const replaceCheckbox = document.createElement( 'input' );
				replaceCheckbox.type = 'checkbox';
				replaceCheckbox.checked = this.shouldReplaceThemeParts();
				replaceCheckbox.id = 'blockshift-replace-theme-parts';
				replaceCheckbox.addEventListener( 'change', () => {
					this.state.replaceThemeParts = replaceCheckbox.checked;
					this.render();
				} );
				const replaceLabel = document.createElement( 'label' );
				replaceLabel.htmlFor = 'blockshift-replace-theme-parts';
				replaceLabel.textContent =
					this.strings.replaceThemeParts ||
					'Replace the theme’s header and footer with the converted default header and footer';
				replaceWrapper.appendChild( replaceCheckbox );
				replaceWrapper.appendChild( replaceLabel );
				replaceWrapper.appendChild(
					createElement(
						'p',
						'description',
						this.strings.replaceThemePartsHelp || ''
					)
				);
				container.appendChild( replaceWrapper );
			}

			const templatesWarning = this.renderUnconvertedTemplatesWarning();
			if ( templatesWarning ) {
				container.appendChild( templatesWarning );
			}

			const buttons = createElement( 'div', 'blockshift-wizard-buttons' );
			const backBtn = createButton(
				this.strings.back || 'Back',
				'button button-secondary'
			);
			backBtn.addEventListener( 'click', () => this.goToPrevious() );
			buttons.appendChild( backBtn );

			const continueBtn = createButton(
				this.strings.continue || 'Continue',
				'button button-primary'
			);
			continueBtn.addEventListener( 'click', () => {
				this.clearNotice();
				this.goToNext();
			} );
			buttons.appendChild( continueBtn );
			container.appendChild( buttons );

			return container;
		}

		renderPagination() {
			const totalPages = Math.max(
				1,
				Math.ceil( this.getFilteredPages().length / this.state.perPage )
			);
			if ( totalPages <= 1 ) {
				return null;
			}
			const pagination = createElement( 'div', 'blockshift-pagination' );
			const prev = createButton( '‹', 'button button-secondary' );
			prev.disabled = this.state.tablePage <= 1;
			prev.addEventListener( 'click', () => {
				if ( this.state.tablePage > 1 ) {
					this.state.tablePage -= 1;
					this.render();
				}
			} );
			pagination.appendChild( prev );

			pagination.appendChild(
				createElement(
					'span',
					null,
					this.state.tablePage + ' / ' + totalPages
				)
			);

			const next = createButton( '›', 'button button-secondary' );
			next.disabled = this.state.tablePage >= totalPages;
			next.addEventListener( 'click', () => {
				if ( this.state.tablePage < totalPages ) {
					this.state.tablePage += 1;
					this.render();
				}
			} );
			pagination.appendChild( next );
			return pagination;
		}

		getFilteredPages() {
			let pages = this.pages.slice();
			const activeTab = this.state.activeTab || '';
			if ( activeTab && this.postTypes.length > 1 ) {
				pages = pages.filter( function ( page ) {
					return ( page.postType || '' ) === activeTab;
				} );
			}
			const q = ( this.state.searchQuery || '' ).trim().toLowerCase();
			if ( q ) {
				pages = pages.filter( function ( page ) {
					return page.title.toLowerCase().indexOf( q ) !== -1;
				} );
			}
			const f = this.state.filterStatus || 'all';
			if ( f === 'eligible' ) {
				pages = pages.filter( function ( page ) {
					return page.conversionStatus !== 'converted';
				} );
			} else if ( f === 'converted' ) {
				pages = pages.filter( function ( page ) {
					return page.conversionStatus === 'converted';
				} );
			} else if ( f === 'failed' ) {
				pages = pages.filter( function ( page ) {
					return page.conversionStatus === 'error';
				} );
			} else if ( f === 'not_converted' ) {
				pages = pages.filter( function ( page ) {
					return page.conversionStatus === 'not_converted';
				} );
			}
			return pages;
		}

		getVisiblePages() {
			const start = ( this.state.tablePage - 1 ) * this.state.perPage;
			return this.getFilteredPages().slice(
				start,
				start + this.state.perPage
			);
		}

		getPageStatusLabel( conversionStatus ) {
			if ( conversionStatus === 'converted' ) {
				return (
					this.strings.statusAlreadyConverted || 'Already converted'
				);
			}
			if ( conversionStatus === 'error' ) {
				return this.strings.statusFailedLastRun || 'Failed last run';
			}
			if ( conversionStatus === 'not_converted' ) {
				return this.strings.statusReady || 'Ready';
			}
			const badgeInfo = STATUS_BADGES[ conversionStatus ];
			return badgeInfo
				? this.strings[ badgeInfo.labelKey ] || conversionStatus
				: conversionStatus;
		}

		normalizeResultMessage( message ) {
			if ( ! message ) {
				return '';
			}
			if (
				message.indexOf(
					'conversion produced no Gutenberg content'
				) !== -1
			) {
				return (
					this.strings.errorNoOutput ||
					'No Gutenberg output was generated. The source may contain unsupported widgets or empty content.'
				);
			}
			return message;
		}

		renderConflictStep() {
			const container = createElement( 'div' );
			container.appendChild(
				createElement(
					'h2',
					'blockshift-wizard-step-title',
					this.strings.conflictsTitle || 'Resolve Conflicts'
				)
			);
			const count = this.getConflictCount();
			const summary = formatString(
				this.strings.conflictDetected ||
					'%1$d selected pages already have a converted version.',
				count
			);
			container.appendChild(
				createElement( 'p', 'blockshift-step-description', summary )
			);

			// "Skip" is offered in every mode, and it is the pre-selected
			// default, because it is the only option that cannot destroy work.
			// It used to be withheld in custom mode and the stored policy
			// rewritten to "overwrite", which silently replaced converted pages
			// the user had since hand-edited.
			const options = [
				{
					key: 'skip',
					label: this.strings.conflictSkip || 'Skip those pages',
				},
				{
					key: 'overwrite',
					label:
						this.strings.conflictOverwrite ||
						'Update existing pages in place (overwrite)',
				},
				{
					key: 'duplicate',
					label:
						this.strings.conflictDuplicate ||
						'Create duplicates with “(Gutenberg)” suffix',
				},
			];

			const wrapper = createElement( 'div', 'blockshift-conflict-options' );
			options.forEach( ( option ) => {
				const label = document.createElement( 'label' );
				const input = document.createElement( 'input' );
				input.type = 'radio';
				input.name = 'blockshift-conflict-policy';
				input.value = option.key;
				input.checked = this.state.conflictPolicy === option.key;
				input.addEventListener( 'change', () => {
					this.state.conflictPolicy = option.key;
				} );
				label.appendChild( input );
				label.appendChild(
					createElement( 'span', null, option.label )
				);
				wrapper.appendChild( label );
			} );
			container.appendChild( wrapper );

			const buttons = createElement( 'div', 'blockshift-wizard-buttons' );
			const backBtn = createButton(
				this.strings.back || 'Back',
				'button button-secondary'
			);
			backBtn.addEventListener( 'click', () => this.goToPrevious() );
			buttons.appendChild( backBtn );

			const continueBtn = createButton(
				this.strings.continue || 'Continue',
				'button button-primary'
			);
			continueBtn.addEventListener( 'click', () => this.goToNext() );
			buttons.appendChild( continueBtn );
			container.appendChild( buttons );

			return container;
		}

		buildReviewStatTile( value, label ) {
			const tile = createElement( 'div', 'blockshift-review-stat' );
			tile.appendChild(
				createElement(
					'div',
					'blockshift-review-stat-value',
					String( value )
				)
			);
			tile.appendChild(
				createElement( 'div', 'blockshift-review-stat-label', label )
			);
			return tile;
		}

		buildReviewSection( title, editStep, bodyBuilder ) {
			const section = createElement( 'div', 'blockshift-review-section' );
			const header = createElement(
				'div',
				'blockshift-review-section-header'
			);
			header.appendChild(
				createElement( 'h3', 'blockshift-review-section-title', title )
			);
			if ( editStep ) {
				const edit = document.createElement( 'a' );
				edit.href = '#';
				edit.className = 'blockshift-review-section-edit';
				edit.textContent = this.strings.editSection || 'Edit';
				edit.addEventListener( 'click', ( e ) => {
					e.preventDefault();
					this.goToStep( editStep );
				} );
				header.appendChild( edit );
			}
			section.appendChild( header );
			const body = createElement( 'div', 'blockshift-review-section-body' );
			bodyBuilder( body );
			section.appendChild( body );
			return section;
		}

		renderReviewStep() {
			const container = createElement( 'div' );
			container.appendChild(
				createElement(
					'h2',
					'blockshift-wizard-step-title',
					this.strings.reviewTitle || 'Review & Confirm'
				)
			);
			container.appendChild(
				createElement(
					'p',
					'blockshift-step-description',
					this.strings.reviewDesc ||
						'Double-check the plan below before starting. You can edit any section from here.'
				)
			);

			const reviewWarnings = this.renderThemeWarnings();
			if ( reviewWarnings ) {
				container.appendChild( reviewWarnings );
			}

			if ( this.willChangeTheme() ) {
				container.appendChild(
					createElement(
						'div',
						'blockshift-alert blockshift-alert-warning blockshift-review-theme-switch',
						formatString(
							this.strings.reviewThemeSwitchNotice ||
								'Site-wide change: starting this conversion switches the active theme from %1$s to %2$s for your entire site, before any page is converted. Cancelling the conversion does not switch it back. To undo it, activate %1$s again under Appearance > Themes.',
							this.getCurrentThemeName(),
							this.getTargetThemeName()
						)
					)
				);
			}

			const reviewTemplatesWarning =
				this.renderUnconvertedTemplatesWarning();
			if ( reviewTemplatesWarning ) {
				container.appendChild( reviewTemplatesWarning );
			}

			const selectedCount = this.state.selectedPageIds.size;
			const convertedSelected = this.getSelectedPages().filter(
				( page ) =>
					page.conversionStatus === 'converted' &&
					! ( this.state.reconvertOutdated && page.isOutdated )
			).length;
			const convertCount = this.state.skipConverted
				? Math.max( 0, selectedCount - convertedSelected )
				: selectedCount;
			const skippedCount = selectedCount - convertCount;
			const headerCount = this.state.selectedHeaderIds.size;
			const footerCount = this.state.selectedFooterIds.size;

			const dashboard = createElement( 'div', 'blockshift-review-dashboard' );

			// Stat tiles row
			const stats = createElement( 'div', 'blockshift-review-stats' );
			stats.appendChild(
				this.buildReviewStatTile(
					convertCount,
					this.strings.reviewStatPages || 'Pages to convert'
				)
			);
			if ( headerCount || footerCount ) {
				stats.appendChild(
					this.buildReviewStatTile(
						headerCount,
						this.strings.reviewStatHeaders || 'Headers'
					)
				);
				stats.appendChild(
					this.buildReviewStatTile(
						footerCount,
						this.strings.reviewStatFooters || 'Footers'
					)
				);
			}
			if ( skippedCount > 0 ) {
				stats.appendChild(
					this.buildReviewStatTile(
						skippedCount,
						this.strings.reviewStatSkipped || 'To skip'
					)
				);
			}
			dashboard.appendChild( stats );

			// Scope section
			dashboard.appendChild(
				this.buildReviewSection(
					this.strings.reviewSectionScope || 'Scope',
					'mode',
					( body ) => {
						const ul = document.createElement( 'ul' );
						const modeLabel =
							this.state.mode === 'auto'
								? this.strings.modeAutoTitle ||
								  'Convert all pages automatically'
								: this.strings.modeCustomTitle ||
								  'Choose specific pages';
						ul.appendChild(
							createElement( 'li', null, modeLabel )
						);
						ul.appendChild(
							createElement(
								'li',
								null,
								formatString(
									'%1$d pages selected, %2$d will convert, %3$d skipped',
									selectedCount,
									convertCount,
									skippedCount
								)
							)
						);
						body.appendChild( ul );
					}
				)
			);

			// Theme section
			dashboard.appendChild(
				this.buildReviewSection(
					this.strings.reviewSectionTheme || 'Theme',
					'theme',
					( body ) => {
						const ul = document.createElement( 'ul' );
						if ( this.willChangeTheme() ) {
							ul.appendChild(
								createElement(
									'li',
									null,
									formatString(
										this.strings.reviewThemeSwitchingTo ||
											'Switching the whole site to: %s',
										this.getTargetThemeName()
									)
								)
							);
							if ( this.shouldCopyCss() ) {
								ul.appendChild(
									createElement(
										'li',
										null,
										this.strings.copyAdditionalCss ||
											'Copy Additional CSS from the current theme'
									)
								);
							}
						} else if ( this.getCurrentThemeName() ) {
							ul.appendChild(
								createElement(
									'li',
									null,
									( this.strings.themeKeepCurrent ||
										'Keep current theme' ) +
										': ' +
										this.getCurrentThemeName()
								)
							);
						}
						body.appendChild( ul );
					}
				)
			);

			// Templates section
			if ( headerCount || footerCount ) {
				dashboard.appendChild(
					this.buildReviewSection(
						this.strings.reviewSectionTemplates || 'Templates',
						'templates',
						( body ) => {
							const ul = document.createElement( 'ul' );
							ul.appendChild(
								createElement(
									'li',
									null,
									formatString(
										this.strings.headerFooterSummary ||
											'%1$d headers and %2$d footers selected for conversion.',
										headerCount,
										footerCount
									)
								)
							);
							const defaultHeader = headerCount
								? this.getTemplateById(
										this.state.defaultHeaderId
								  )
								: null;
							const defaultFooter = footerCount
								? this.getTemplateById(
										this.state.defaultFooterId
								  )
								: null;
							const headerTitle = defaultHeader
								? defaultHeader.title
								: '—';
							const footerTitle = defaultFooter
								? defaultFooter.title
								: '—';
							ul.appendChild(
								createElement(
									'li',
									null,
									formatString(
										this.strings.headerFooterDefaults ||
											'Default header: %1$s — Default footer: %2$s',
										headerTitle,
										footerTitle
									)
								)
							);
							body.appendChild( ul );
						}
					)
				);
			}

			// Conflicts section
			if ( this.shouldShowConflictStep() ) {
				dashboard.appendChild(
					this.buildReviewSection(
						this.strings.reviewSectionConflicts || 'Conflicts',
						'conflicts',
						( body ) => {
							let policyLabel = '';
							switch ( this.state.conflictPolicy ) {
								case 'overwrite':
									policyLabel =
										this.strings.conflictOverwrite ||
										'Update existing pages in place (overwrite)';
									break;
								case 'duplicate':
									policyLabel =
										this.strings.conflictDuplicate ||
										'Create duplicates with \u201C(Gutenberg)\u201D suffix';
									break;
								default:
									policyLabel =
										this.strings.conflictSkip ||
										'Skip those pages';
							}
							const ul = document.createElement( 'ul' );
							ul.appendChild(
								createElement( 'li', null, policyLabel )
							);
							body.appendChild( ul );
						}
					)
				);
			}

			container.appendChild( dashboard );

			// Safety note
			const safety = createElement( 'div', 'blockshift-safety-note' );
			safety.appendChild(
				createElement( 'span', 'blockshift-safety-note-icon', '\u{1F6E1}' )
			);
			safety.appendChild(
				createElement(
					'span',
					null,
					this.strings.safetyNote ||
						'Recommended to run on a staging environment if your site is live. Keep this tab open until the conversion finishes.'
				)
			);
			container.appendChild( safety );

			const buttons = createElement( 'div', 'blockshift-wizard-buttons' );
			const backBtn = createButton(
				this.strings.back || 'Back',
				'button button-secondary'
			);
			backBtn.addEventListener( 'click', () => this.goToPrevious() );
			const buttonsLeft = createElement(
				'div',
				'blockshift-wizard-buttons-left'
			);
			buttonsLeft.appendChild( backBtn );
			buttons.appendChild( buttonsLeft );

			const buttonsRight = createElement(
				'div',
				'blockshift-wizard-buttons-right'
			);
			const startBtn = createButton(
				this.strings.startConversion || 'Start Conversion',
				'button button-primary button-large'
			);
			startBtn.disabled = this.state.isSubmitting;
			startBtn.addEventListener( 'click', () => {
				if ( ! this.state.isSubmitting ) {
					this.startConversion();
				}
			} );
			buttonsRight.appendChild( startBtn );
			buttons.appendChild( buttonsRight );
			container.appendChild( buttons );

			return container;
		}

		renderProgressStep() {
			const container = createElement( 'div' );
			container.appendChild(
				createElement(
					'h2',
					'blockshift-wizard-step-title',
					this.strings.progressTitle || 'Progress & Results'
				)
			);

			if ( ! this.state.job ) {
				container.appendChild(
					createElement(
						'p',
						null,
						this.strings.processing || 'Processing…'
					)
				);
				return container;
			}

			if ( this.state.resumed ) {
				container.appendChild(
					createElement(
						'div',
						'blockshift-alert blockshift-alert-info',
						this.strings.resumeJob ||
							'Resuming an active conversion job.'
					)
				);
			}

			const progressWarnings = this.renderThemeWarnings();
			if ( progressWarnings ) {
				container.appendChild( progressWarnings );
			}

			const job = this.state.job;
			const progressBar = createElement(
				'div',
				'blockshift-progress-bar blockshift-progress-bar-large'
			);
			const percent = job.total
				? Math.min(
						100,
						Math.round( ( job.processed / job.total ) * 100 )
				  )
				: 0;
			const bar = document.createElement( 'span' );
			bar.style.width = percent + '%';
			progressBar.appendChild( bar );
			container.appendChild( progressBar );

			const summary = createElement( 'div', 'blockshift-progress-summary' );
			const successCount =
				job.counts && job.counts.success ? job.counts.success : 0;
			const skippedCount =
				job.counts && job.counts.skipped ? job.counts.skipped : 0;
			const errorCount =
				job.counts && job.counts.error ? job.counts.error : 0;

			const makeTile = function ( value, label, modifier ) {
				const tile = createElement(
					'div',
					'blockshift-stat-tile' +
						( modifier ? ' blockshift-stat-tile--' + modifier : '' )
				);
				tile.appendChild(
					createElement(
						'div',
						'blockshift-stat-tile-value',
						String( value )
					)
				);
				tile.appendChild(
					createElement( 'div', 'blockshift-stat-tile-label', label )
				);
				return tile;
			};

			summary.appendChild(
				makeTile(
					successCount,
					this.strings.converted || 'Converted',
					successCount > 0 ? 'success' : 'muted'
				)
			);
			summary.appendChild(
				makeTile(
					skippedCount,
					this.strings.skipped || 'Skipped',
					'muted'
				)
			);
			summary.appendChild(
				makeTile(
					errorCount,
					this.strings.errors || 'Errors',
					errorCount > 0 ? 'error' : 'muted'
				)
			);
			summary.appendChild(
				makeTile(
					formatDuration( job.duration ),
					this.strings.duration || 'Duration',
					'muted'
				)
			);
			container.appendChild( summary );

			if ( job.status === 'completed' && this.config.feedbackEnabled ) {
				const fbRunRow = createElement(
					'div',
					'blockshift-feedback-run-row'
				);
				const fbRunBtn = this.buildActionPill( {
					variant: 'feedback',
					label: this.strings.feedbackButtonRun || 'Send Feedback',
					iconPath: [
						'M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z',
					],
					onClick: () => {
						const allIds = ( this.state.job.results || [] )
							.map( function ( r ) {
								return Number( r.id );
							} )
							.filter( Boolean );
						this.openFeedbackModal( allIds );
					},
				} );
				fbRunRow.appendChild( fbRunBtn );
				container.appendChild( fbRunRow );
			}

			let message = '';
			if ( job.status === 'completed' ) {
				message =
					errorCount > 0
						? formatString(
								this.strings.jobCompletedWithErrors ||
									'Conversion finished with issues in %s.',
								formatDuration( job.duration )
						  )
						: formatString(
								this.strings.jobCompleted ||
									'Conversion completed successfully in %s.',
								formatDuration( job.duration )
						  );
			} else {
				message = this.strings.jobRunning || 'Conversion in progress…';
			}
			container.appendChild(
				createElement( 'p', 'blockshift-step-description', message )
			);

			const resultsTable = this.renderResultsTable();
			if ( resultsTable ) {
				container.appendChild( resultsTable );
			}

			const actions = createElement( 'div', 'blockshift-results-actions' );
			if ( job.status !== 'completed' ) {
				const cancelBtn = createButton(
					this.strings.cancel || 'Cancel',
					'button button-secondary'
				);
				cancelBtn.addEventListener( 'click', () => {
					if ( this.state.isSubmitting ) {
						return;
					}
					this.state.isSubmitting = true;
					this.render();
					this.cancelCurrentJob();
				} );
				actions.appendChild( cancelBtn );
			}
			if ( job.status === 'completed' ) {
				actions.appendChild(
					this.buildActionPill( {
						variant: 'view-secondary',
						href: 'edit.php?post_type=page',
						label: this.strings.viewPages || 'View converted pages',
						iconPath: [
							'M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z',
							'M14 2v6h6',
							'M16 13H8',
							'M16 17H8',
							'M10 9H8',
						],
					} )
				);
				actions.appendChild(
					this.buildActionPill( {
						variant: 'neutral',
						label: this.strings.startNew || 'Start new conversion',
						iconPath: [ 'M12 5v14', 'M5 12h14' ],
						onClick: () => this.resetWizard(),
					} )
				);
			}
			container.appendChild( actions );

			return container;
		}

		buildActionPill( opts ) {
			const svgNS = 'http://www.w3.org/2000/svg';
			const el = opts.href
				? document.createElement( 'a' )
				: document.createElement( 'button' );
			el.className =
				'blockshift-action-pill blockshift-action-pill--' +
				( opts.variant || 'default' );
			if ( opts.href ) {
				el.href = opts.href;
				if ( opts.external ) {
					el.target = '_blank';
					el.rel = 'noopener noreferrer';
				}
			} else {
				el.type = 'button';
			}
			if ( opts.title ) {
				el.title = opts.title;
			}
			if ( opts.onClick ) {
				el.addEventListener( 'click', opts.onClick );
			}
			if ( opts.iconPath ) {
				const svg = document.createElementNS( svgNS, 'svg' );
				svg.setAttribute( 'class', 'blockshift-action-pill-icon' );
				svg.setAttribute( 'viewBox', '0 0 24 24' );
				svg.setAttribute( 'fill', 'none' );
				svg.setAttribute( 'stroke', 'currentColor' );
				svg.setAttribute( 'stroke-width', '2' );
				svg.setAttribute( 'stroke-linecap', 'round' );
				svg.setAttribute( 'stroke-linejoin', 'round' );
				svg.setAttribute( 'aria-hidden', 'true' );
				if ( Array.isArray( opts.iconPath ) ) {
					opts.iconPath.forEach( function ( d ) {
						const p = document.createElementNS( svgNS, 'path' );
						p.setAttribute( 'd', d );
						svg.appendChild( p );
					} );
				} else {
					const p = document.createElementNS( svgNS, 'path' );
					p.setAttribute( 'd', opts.iconPath );
					svg.appendChild( p );
				}
				el.appendChild( svg );
			}
			if ( opts.label ) {
				el.appendChild(
					createElement(
						'span',
						'blockshift-action-pill-label',
						opts.label
					)
				);
			}
			return el;
		}

		buildResultsTable( results ) {
			const wrapper = createElement(
				'div',
				'blockshift-results-table blockshift-table-wrapper'
			);
			const table = createElement( 'table', 'blockshift-wizard-table' );
			const thead = document.createElement( 'thead' );
			const headRow = document.createElement( 'tr' );
			// Checkbox column for multi-item feedback selection
			if (
				this.config.feedbackEnabled &&
				this.state.job &&
				this.state.job.status === 'completed'
			) {
				const cbTh = document.createElement( 'th' );
				cbTh.style.cssText = 'width:28px;padding-right:0;';
				headRow.appendChild( cbTh );
			}
			[
				this.strings.tableTitle || 'Title',
				this.strings.tableStatus || 'Status',
				this.strings.duration || 'Duration',
				this.strings.tableActions || 'Actions',
			].forEach( ( heading ) => {
				const th = document.createElement( 'th' );
				th.textContent = heading;
				headRow.appendChild( th );
			} );
			thead.appendChild( headRow );
			table.appendChild( thead );

			const tbody = document.createElement( 'tbody' );
			results.forEach( ( result ) => {
				const tr = document.createElement( 'tr' );

				// Per-row checkbox for multi-item feedback selection
				if (
					this.config.feedbackEnabled &&
					this.state.job &&
					this.state.job.status === 'completed'
				) {
					const cbTd = document.createElement( 'td' );
					cbTd.style.cssText = 'width:28px;padding-right:0;';
					const cb = document.createElement( 'input' );
					cb.type = 'checkbox';
					cb.checked = this.state.feedbackCheckedIds.has(
						Number( result.id )
					);
					cb.addEventListener( 'change', () => {
						const sid = Number( result.id );
						if ( cb.checked ) {
							this.state.feedbackCheckedIds.add( sid );
						} else {
							this.state.feedbackCheckedIds.delete( sid );
						}
						this.render();
					} );
					cbTd.appendChild( cb );
					tr.appendChild( cbTd );
				}

				const titleTd = document.createElement( 'td' );
				const titleWrapper = createElement( 'div', null, result.title );
				titleTd.appendChild( titleWrapper );
				const metaParts = [];
				const typeLabel =
					result.type === 'page' && result.postTypeLabel
						? String( result.postTypeLabel )
						: this.formatResultType( result.type );
				if ( typeLabel ) {
					metaParts.push( typeLabel );
				}
				const roleLabel = this.formatResultRole( result.role );
				if ( roleLabel ) {
					metaParts.push( roleLabel );
				}
				if ( result.type === 'header' || result.type === 'footer' ) {
					const templateInfo = this.getTemplateById( result.id );
					if ( templateInfo && templateInfo.sourceLabel ) {
						metaParts.push( templateInfo.sourceLabel );
					}
				}
				if ( metaParts.length ) {
					titleTd.appendChild(
						createElement(
							'div',
							'blockshift-result-meta',
							metaParts.join( ' · ' )
						)
					);
				}
				tr.appendChild( titleTd );

				const statusTd = document.createElement( 'td' );
				statusTd.className = 'status';
				const resultConfig = RESULT_STATUS[ result.status ] || {
					badge: 'not_converted',
					labelKey: 'statusUnknown',
				};
				const badgeInfo =
					STATUS_BADGES[ resultConfig.badge ] ||
					STATUS_BADGES.not_converted;
				const badge = createElement(
					'span',
					'blockshift-status-badge ' + badgeInfo.className,
					this.strings[ resultConfig.labelKey ] || result.status
				);
				statusTd.appendChild( badge );
				const displayMessage = this.normalizeResultMessage(
					result.message
				);
				if ( displayMessage ) {
					statusTd.appendChild(
						createElement( 'div', null, displayMessage )
					);
				}
				tr.appendChild( statusTd );

				const durationTd = document.createElement( 'td' );
				durationTd.className = 'duration';
				durationTd.textContent = formatDuration( result.duration );
				tr.appendChild( durationTd );

				const actionsTd = document.createElement( 'td' );
				actionsTd.className = 'actions';
				const actionGroup = createElement(
					'div',
					'blockshift-action-group'
				);

				if ( result.viewUrl ) {
					actionGroup.appendChild(
						this.buildActionPill( {
							variant: 'view',
							href: result.viewUrl,
							external: true,
							label: this.strings.viewConverted || 'View',
							title:
								this.strings.viewConvertedTooltip ||
								'View converted page',
							iconPath: [
								'M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z',
								'M12 15a3 3 0 100-6 3 3 0 000 6z',
							],
						} )
					);
				}
				if ( result.status === 'error' && result.type === 'page' ) {
					actionGroup.appendChild(
						this.buildActionPill( {
							variant: 'retry',
							label: this.strings.retry || 'Retry',
							title:
								this.strings.retryTooltip ||
								'Retry this conversion',
							iconPath: [
								'M1 4v6h6',
								'M3.51 15a9 9 0 102.13-9.36L1 10',
							],
							onClick: ( event ) => {
								event.preventDefault();
								this.retryConversionForPage( result.id );
							},
						} )
					);
				}
				// Per-item feedback button
				if (
					this.config.feedbackEnabled &&
					this.config.feedbackNonce &&
					this.state.job &&
					this.state.job.id
				) {
					actionGroup.appendChild(
						this.buildActionPill( {
							variant: 'feedback',
							label:
								this.strings.feedbackButtonItem || 'Feedback',
							title:
								this.strings.feedbackButtonItem ||
								'Send feedback for this item',
							iconPath: [
								'M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z',
							],
							onClick: () => {
								this.openItemFeedbackModal(
									Number( result.id ),
									result.title || '',
									String( this.state.job.id )
								);
							},
						} )
					);
				}
				actionsTd.appendChild( actionGroup );
				tr.appendChild( actionsTd );

				tbody.appendChild( tr );
			} );
			table.appendChild( tbody );
			wrapper.appendChild( table );
			return wrapper;
		}

		renderResultsTable() {
			if (
				! this.state.job ||
				! Array.isArray( this.state.job.results ) ||
				! this.state.job.results.length
			) {
				return null;
			}
			const results = this.state.job.results;
			const errors = results.filter( function ( r ) {
				return r.status === 'error' || r.status === 'partial';
			} );
			const successes = results.filter( function ( r ) {
				return r.status === 'success' || r.status === 'skipped';
			} );
			const container = createElement( 'div', 'blockshift-results-sections' );

			// Multi-item feedback selection bar — shown when any checkboxes are checked
			const checkedCount = this.state.feedbackCheckedIds.size;
			if (
				checkedCount > 0 &&
				this.config.feedbackEnabled &&
				this.state.job.status === 'completed'
			) {
				const bar = createElement(
					'div',
					'blockshift-feedback-selection-bar'
				);
				const selLabel = formatString(
					this.strings.feedbackButtonSelected ||
						'Send Feedback for Selected (%d)',
					checkedCount
				);
				const selBtn = createButton(
					selLabel,
					'button button-primary blockshift-feedback-sel-btn'
				);
				selBtn.addEventListener( 'click', () => {
					const ids = Array.from( this.state.feedbackCheckedIds );
					this.openFeedbackModal( ids );
				} );
				bar.appendChild( selBtn );
				const clearBtn = document.createElement( 'button' );
				clearBtn.type = 'button';
				clearBtn.className = 'button-link blockshift-feedback-clear-btn';
				clearBtn.textContent =
					this.strings.clearSelection || 'Clear selection';
				clearBtn.addEventListener( 'click', () => {
					this.state.feedbackCheckedIds.clear();
					this.render();
				} );
				bar.appendChild( clearBtn );
				container.appendChild( bar );
			}

			if ( errors.length ) {
				container.appendChild(
					createElement(
						'h3',
						'blockshift-results-section-title blockshift-results-section-title--error',
						this.strings.resultsNeedsAttention || 'Needs attention'
					)
				);
				container.appendChild( this.buildResultsTable( errors ) );
			}
			if ( successes.length ) {
				container.appendChild(
					createElement(
						'h3',
						'blockshift-results-section-title blockshift-results-section-title--success',
						this.strings.resultsCompleted ||
							'Completed successfully'
					)
				);
				container.appendChild( this.buildResultsTable( successes ) );
			}
			return container;
		}

		// ── Feedback feature ─────────────────────────────────────────────────

		/**
		 * Open the full or multi-item feedback modal.
		 * sourceIds: array of source post IDs to include.
		 * @param {Array} sourceIds
		 */
		openFeedbackModal( sourceIds ) {
			this.closeFeedbackModal();
			const job = this.state.job;
			if ( ! job || ! this.config.feedbackNonce ) {
				return;
			}
			const jobId = String( job.id || '' );

			const overlay = document.createElement( 'div' );
			overlay.id = 'blockshift-feedback-overlay';
			overlay.style.cssText =
				'position:fixed;top:0;left:0;right:0;bottom:0;z-index:100000;display:flex;align-items:center;justify-content:center;background:rgba(0,0,0,0.55);padding:20px;box-sizing:border-box;';

			const modal = document.createElement( 'div' );
			modal.setAttribute( 'role', 'dialog' );
			modal.setAttribute( 'aria-modal', 'true' );
			modal.style.cssText =
				'background:#fff;border-radius:8px;padding:28px 32px;max-width:520px;width:100%;max-height:85vh;overflow-y:auto;box-shadow:0 12px 48px rgba(0,0,0,0.22);';

			const h2 = document.createElement( 'h2' );
			h2.style.cssText =
				'margin:0 0 20px;font-size:17px;font-weight:600;color:#1d2327;';
			h2.textContent =
				this.strings.feedbackModalTitle || 'How did the conversion go?';
			modal.appendChild( h2 );

			// Issue type dropdown
			const issueWrap = createElement( 'div', null );
			issueWrap.style.cssText = 'margin-bottom:16px;';
			const issueLbl = createElement(
				'label',
				null,
				this.strings.feedbackIssueLabel || 'Issue type'
			);
			issueLbl.style.cssText =
				'display:block;font-size:13px;font-weight:500;margin-bottom:6px;color:#1d2327;';
			issueWrap.appendChild( issueLbl );
			const issueSelect = document.createElement( 'select' );
			issueSelect.style.cssText =
				'width:100%;padding:6px 8px;border:1px solid #c3c4c7;border-radius:4px;font-size:13px;';
			[
				[ '', this.strings.feedbackNoIssue || 'No issue' ],
				[
					'layout',
					this.strings.feedbackIssueLayout || 'Layout issue',
				],
				[
					'missing_content',
					this.strings.feedbackIssueMissing || 'Missing content',
				],
				[
					'unsupported_widget',
					this.strings.feedbackIssueWidget || 'Unsupported widget',
				],
				[
					'css_styling',
					this.strings.feedbackIssueCss || 'CSS/styling',
				],
				[
					'ai_quality',
					this.strings.feedbackIssueAi || 'AI output quality',
				],
				[ 'other', this.strings.feedbackIssueOther || 'Other' ],
			].forEach( function ( pair ) {
				const opt = document.createElement( 'option' );
				opt.value = pair[ 0 ];
				opt.textContent = pair[ 1 ];
				issueSelect.appendChild( opt );
			} );
			issueWrap.appendChild( issueSelect );
			modal.appendChild( issueWrap );

			// Issue detail field (shown only when an issue type is selected)
			const detailWrap = createElement( 'div', null );
			detailWrap.style.cssText = 'margin-bottom:16px;display:none;';
			const detailLbl = createElement(
				'label',
				null,
				this.strings.feedbackIssueDetailLabel || 'Describe the issue'
			);
			detailLbl.style.cssText =
				'display:block;font-size:13px;font-weight:500;margin-bottom:6px;color:#1d2327;';
			detailWrap.appendChild( detailLbl );
			const detailInput = document.createElement( 'input' );
			detailInput.type = 'text';
			detailInput.maxLength = 500;
			detailInput.style.cssText =
				'width:100%;padding:6px 8px;border:1px solid #c3c4c7;border-radius:4px;font-size:13px;box-sizing:border-box;';
			detailWrap.appendChild( detailInput );
			modal.appendChild( detailWrap );
			issueSelect.addEventListener( 'change', function () {
				detailWrap.style.display = issueSelect.value ? 'block' : 'none';
			} );

			// Notes textarea
			const noteWrap = createElement( 'div', null );
			noteWrap.style.cssText = 'margin-bottom:16px;';
			const noteLbl = createElement(
				'label',
				null,
				this.strings.feedbackNoteLabel || 'Any additional notes?'
			);
			noteLbl.style.cssText =
				'display:block;font-size:13px;font-weight:500;margin-bottom:6px;color:#1d2327;';
			noteWrap.appendChild( noteLbl );
			const noteTA = document.createElement( 'textarea' );
			noteTA.rows = 3;
			noteTA.maxLength = 2000;
			noteTA.style.cssText =
				'width:100%;padding:6px 8px;border:1px solid #c3c4c7;border-radius:4px;font-size:13px;box-sizing:border-box;resize:vertical;';
			noteWrap.appendChild( noteTA );
			modal.appendChild( noteWrap );

			// Consent — unchecked by default, mandatory
			const consentLbl = document.createElement( 'label' );
			consentLbl.style.cssText =
				'display:flex;gap:8px;align-items:flex-start;margin-bottom:20px;cursor:pointer;';
			const consentCb = document.createElement( 'input' );
			consentCb.type = 'checkbox';
			consentCb.checked = false;
			consentCb.style.cssText = 'margin-top:3px;flex-shrink:0;';
			const consentSpan = document.createElement( 'span' );
			consentSpan.style.cssText =
				'font-size:12px;color:#50575e;line-height:1.5;';
			consentSpan.textContent =
				this.strings.feedbackConsentLabel ||
				'I consent to sending this conversion report to the plugin developer for quality improvement. It includes my site domain and a hashed site URL, the plugin, WordPress and PHP versions, the active theme and locale, my browser and screen details, the conversion run data, my rating and notes, and the original Elementor data and converted content of each page I select. Page content is sent as-is, is not anonymised, and may contain personal data.';
			consentLbl.appendChild( consentCb );
			consentLbl.appendChild( consentSpan );
			modal.appendChild( consentLbl );

			// Action buttons row
			const actRow = createElement( 'div', null );
			actRow.style.cssText =
				'display:flex;gap:8px;align-items:center;flex-wrap:wrap;';
			const errSpan = createElement( 'span', null );
			errSpan.style.cssText =
				'flex:1;font-size:12px;color:#d63638;min-width:0;';
			actRow.appendChild( errSpan );
			const cancelBtn = document.createElement( 'button' );
			cancelBtn.type = 'button';
			cancelBtn.className = 'button';
			cancelBtn.textContent = this.strings.feedbackCancel || 'Cancel';
			cancelBtn.addEventListener( 'click', () =>
				this.closeFeedbackModal()
			);
			actRow.appendChild( cancelBtn );
			const submitBtn = document.createElement( 'button' );
			submitBtn.type = 'button';
			submitBtn.className = 'button button-primary';
			submitBtn.textContent =
				this.strings.feedbackSubmit || 'Send Feedback';
			submitBtn.disabled = true; // disabled until consent checked
			actRow.appendChild( submitBtn );
			modal.appendChild( actRow );

			// Enable submit when consent is checked
			consentCb.addEventListener( 'change', function () {
				submitBtn.disabled = ! consentCb.checked;
			} );

			overlay.appendChild( modal );
			document.body.appendChild( overlay );
			this._feedbackOverlay = overlay;

			// Close on backdrop click
			overlay.addEventListener( 'click', ( e ) => {
				if ( e.target === overlay ) {
					this.closeFeedbackModal();
				}
			} );

			const self = this;
			submitBtn.addEventListener( 'click', function () {
				if ( ! consentCb.checked ) {
					return;
				}
				submitBtn.disabled = true;
				cancelBtn.disabled = true;
				submitBtn.textContent =
					self.strings.feedbackSending || 'Sending…';
				errSpan.textContent = '';

				const fd = new FormData();
				fd.append( 'action', 'blockshift_submit_feedback' );
				fd.append( 'nonce', self.config.feedbackNonce );
				fd.append( 'job_id', jobId );
				fd.append( 'consent_given', 'true' );

				fd.append( 'issue_type', issueSelect.value || '' );
				fd.append( 'issue_detail', detailInput.value || '' );
				fd.append( 'user_note', noteTA.value || '' );
				sourceIds.forEach( function ( id ) {
					fd.append( 'selected_source_ids[]', String( id ) );
				} );
				fd.append( 'user_agent', navigator.userAgent );
				fd.append( 'screen_width', String( window.screen.width ) );
				fd.append( 'screen_height', String( window.screen.height ) );
				fd.append( 'viewport_width', String( window.innerWidth ) );
				fd.append( 'viewport_height', String( window.innerHeight ) );
				fd.append(
					'device_pixel_ratio',
					String( window.devicePixelRatio || 1 )
				);

				fetch( self.config.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: fd,
				} )
					.then( function ( r ) {
						return r.json();
					} )
					.then( function ( response ) {
						if ( response.success ) {
							const fbId =
								response.data && response.data.feedback_id
									? String( response.data.feedback_id )
									: '';
							self.closeFeedbackModal();
							self.showFeedbackConfirm(
								formatString(
									self.strings.feedbackSuccess ||
										'Thank you! Feedback submitted (ID: %s).',
									fbId
								)
							);
						} else {
							const msg =
								response.data && response.data.error
									? String( response.data.error )
									: self.strings.aiImproveError ||
									  'An unexpected error occurred.';
							errSpan.textContent = msg;
							submitBtn.disabled = false;
							cancelBtn.disabled = false;
							submitBtn.textContent =
								self.strings.feedbackSubmit || 'Send Feedback';
						}
					} )
					.catch( function ( err ) {
						errSpan.textContent =
							err.message ||
							self.strings.aiImproveError ||
							'An unexpected error occurred.';
						submitBtn.disabled = false;
						cancelBtn.disabled = false;
						submitBtn.textContent =
							self.strings.feedbackSubmit || 'Send Feedback';
					} );
			} );
		}

		/**
		 * Open the compact per-item feedback modal (stars + note only).
		 * @param {string|number} sourceId
		 * @param {string}        title
		 * @param {string}        jobId
		 */
		openItemFeedbackModal( sourceId, title, jobId ) {
			this.closeFeedbackModal();
			if ( ! this.config.feedbackNonce ) {
				return;
			}

			const overlay = document.createElement( 'div' );
			overlay.id = 'blockshift-feedback-overlay';
			overlay.style.cssText =
				'position:fixed;top:0;left:0;right:0;bottom:0;z-index:100000;display:flex;align-items:center;justify-content:center;background:rgba(0,0,0,0.55);padding:20px;box-sizing:border-box;';

			const modal = document.createElement( 'div' );
			modal.setAttribute( 'role', 'dialog' );
			modal.setAttribute( 'aria-modal', 'true' );
			modal.style.cssText =
				'background:#fff;border-radius:8px;padding:28px 32px;max-width:400px;width:100%;max-height:85vh;overflow-y:auto;box-shadow:0 12px 48px rgba(0,0,0,0.22);';

			const h2 = document.createElement( 'h2' );
			h2.style.cssText =
				'margin:0 0 4px;font-size:17px;font-weight:600;color:#1d2327;';
			h2.textContent =
				this.strings.feedbackItemTitle || 'How did this page convert?';
			modal.appendChild( h2 );

			if ( title ) {
				const sub = createElement( 'p', null, title );
				sub.style.cssText =
					'margin:0 0 16px;font-size:12px;color:#787c82;';
				modal.appendChild( sub );
			} else {
				modal.style.marginBottom = '16px';
			}

			// Item note
			const noteLbl = createElement(
				'label',
				null,
				this.strings.feedbackNoteLabel || 'Any additional notes?'
			);
			noteLbl.style.cssText =
				'display:block;font-size:13px;font-weight:500;margin-bottom:6px;color:#1d2327;';
			modal.appendChild( noteLbl );
			const noteTA = document.createElement( 'textarea' );
			noteTA.rows = 3;
			noteTA.maxLength = 1000;
			noteTA.style.cssText =
				'width:100%;padding:6px 8px;border:1px solid #c3c4c7;border-radius:4px;font-size:13px;box-sizing:border-box;resize:vertical;margin-bottom:16px;';
			modal.appendChild( noteTA );

			// Consent — unchecked by default
			const consentLbl = document.createElement( 'label' );
			consentLbl.style.cssText =
				'display:flex;gap:8px;align-items:flex-start;margin-bottom:20px;cursor:pointer;';
			const consentCb = document.createElement( 'input' );
			consentCb.type = 'checkbox';
			consentCb.checked = false;
			consentCb.style.cssText = 'margin-top:3px;flex-shrink:0;';
			const consentSpan = document.createElement( 'span' );
			consentSpan.style.cssText =
				'font-size:12px;color:#50575e;line-height:1.5;';
			consentSpan.textContent =
				this.strings.feedbackConsentLabel ||
				'I consent to sending this conversion report to the plugin developer for quality improvement. It includes my site domain and a hashed site URL, the plugin, WordPress and PHP versions, the active theme and locale, my browser and screen details, the conversion run data, my rating and notes, and the original Elementor data and converted content of each page I select. Page content is sent as-is, is not anonymised, and may contain personal data.';
			consentLbl.appendChild( consentCb );
			consentLbl.appendChild( consentSpan );
			modal.appendChild( consentLbl );

			// Actions
			const actRow = createElement( 'div', null );
			actRow.style.cssText =
				'display:flex;gap:8px;align-items:center;flex-wrap:wrap;';
			const errSpan = createElement( 'span', null );
			errSpan.style.cssText =
				'flex:1;font-size:12px;color:#d63638;min-width:0;';
			actRow.appendChild( errSpan );
			const cancelBtn = document.createElement( 'button' );
			cancelBtn.type = 'button';
			cancelBtn.className = 'button';
			cancelBtn.textContent = this.strings.feedbackCancel || 'Cancel';
			cancelBtn.addEventListener( 'click', () =>
				this.closeFeedbackModal()
			);
			actRow.appendChild( cancelBtn );
			const submitBtn = document.createElement( 'button' );
			submitBtn.type = 'button';
			submitBtn.className = 'button button-primary';
			submitBtn.textContent =
				this.strings.feedbackSubmit || 'Send Feedback';
			submitBtn.disabled = true;
			actRow.appendChild( submitBtn );
			modal.appendChild( actRow );

			consentCb.addEventListener( 'change', function () {
				submitBtn.disabled = ! consentCb.checked;
			} );

			overlay.appendChild( modal );
			document.body.appendChild( overlay );
			this._feedbackOverlay = overlay;

			overlay.addEventListener( 'click', ( e ) => {
				if ( e.target === overlay ) {
					this.closeFeedbackModal();
				}
			} );

			const self = this;
			submitBtn.addEventListener( 'click', function () {
				if ( ! consentCb.checked ) {
					return;
				}
				submitBtn.disabled = true;
				cancelBtn.disabled = true;
				submitBtn.textContent =
					self.strings.feedbackSending || 'Sending…';
				errSpan.textContent = '';

				const fd = new FormData();
				fd.append( 'action', 'blockshift_submit_feedback' );
				fd.append( 'nonce', self.config.feedbackNonce );
				fd.append( 'job_id', jobId || '' );
				fd.append( 'consent_given', 'true' );
				fd.append( 'selected_source_ids[]', String( sourceId ) );

				if ( noteTA.value ) {
					fd.append( 'item_notes[' + sourceId + ']', noteTA.value );
				}
				fd.append( 'user_agent', navigator.userAgent );
				fd.append( 'screen_width', String( window.screen.width ) );
				fd.append( 'screen_height', String( window.screen.height ) );
				fd.append( 'viewport_width', String( window.innerWidth ) );
				fd.append( 'viewport_height', String( window.innerHeight ) );
				fd.append(
					'device_pixel_ratio',
					String( window.devicePixelRatio || 1 )
				);

				fetch( self.config.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: fd,
				} )
					.then( function ( r ) {
						return r.json();
					} )
					.then( function ( response ) {
						if ( response.success ) {
							const fbId =
								response.data && response.data.feedback_id
									? String( response.data.feedback_id )
									: '';
							self.closeFeedbackModal();
							self.showFeedbackConfirm(
								formatString(
									self.strings.feedbackSuccess ||
										'Thank you! Feedback submitted (ID: %s).',
									fbId
								)
							);
						} else {
							const msg =
								response.data && response.data.error
									? String( response.data.error )
									: self.strings.aiImproveError ||
									  'An unexpected error occurred.';
							errSpan.textContent = msg;
							submitBtn.disabled = false;
							cancelBtn.disabled = false;
							submitBtn.textContent =
								self.strings.feedbackSubmit || 'Send Feedback';
						}
					} )
					.catch( function ( err ) {
						errSpan.textContent =
							err.message ||
							self.strings.aiImproveError ||
							'An unexpected error occurred.';
						submitBtn.disabled = false;
						cancelBtn.disabled = false;
						submitBtn.textContent =
							self.strings.feedbackSubmit || 'Send Feedback';
					} );
			} );
		}

		closeFeedbackModal() {
			if ( this._feedbackOverlay ) {
				this._feedbackOverlay.remove();
				this._feedbackOverlay = null;
			}
		}

		showFeedbackConfirm( message ) {
			this.state.notice = { type: 'success', message };
			this.render();
			const capturedMsg = message;
			setTimeout( () => {
				if (
					this.state.notice &&
					this.state.notice.message === capturedMsg
				) {
					this.state.notice = null;
					this.render();
				}
			}, 8000 );
		}

		// ── End Feedback feature ──────────────────────────────────────────────

		// ── Compatibility warning popover ─────────────────────────────────────

		openWarningPopover( triggerEl, page ) {
			this.closeWarningPopover();
			const pop = this.buildWarningPopover( page );
			pop.style.position = 'fixed';
			pop.style.width = '300px';
			document.body.appendChild( pop );

			const rect = triggerEl.getBoundingClientRect();
			const popW = 300;
			let left = rect.left;
			if ( left + popW > window.innerWidth - 10 ) {
				left = window.innerWidth - popW - 10;
			}
			pop.style.left = left + 'px';

			const spaceBelow = window.innerHeight - rect.bottom;
			if ( spaceBelow >= 180 ) {
				pop.style.top = rect.bottom + 6 + 'px';
			} else {
				pop.style.bottom = window.innerHeight - rect.top + 6 + 'px';
			}

			this._activePopover = pop;
			this._popoverTrigger = triggerEl;

			const outside = ( e ) => {
				if (
					! pop.contains( e.target ) &&
					! triggerEl.contains( e.target )
				) {
					this.closeWarningPopover();
				}
			};
			const escape = ( e ) => {
				if ( e.key === 'Escape' ) {
					this.closeWarningPopover();
				}
			};
			setTimeout(
				() => document.addEventListener( 'click', outside ),
				0
			);
			document.addEventListener( 'keydown', escape );
			this._popoverOutside = outside;
			this._popoverEscape = escape;
		}

		closeWarningPopover() {
			if ( this._activePopover ) {
				this._activePopover.remove();
				this._activePopover = null;
				this._popoverTrigger = null;
			}
			if ( this._popoverOutside ) {
				document.removeEventListener( 'click', this._popoverOutside );
				this._popoverOutside = null;
			}
			if ( this._popoverEscape ) {
				document.removeEventListener( 'keydown', this._popoverEscape );
				this._popoverEscape = null;
			}
		}

		buildWarningPopover( page ) {
			const warnings = page.warnings || {};
			const pop = createElement( 'div', 'blockshift-warn-popover' );

			// Header
			const hdr = createElement( 'div', 'blockshift-warn-popover-header' );
			const hTitle = createElement(
				'span',
				'blockshift-warn-popover-title',
				this.strings.compatPopoverTitle || 'Compatibility Notes'
			);
			const closeBtn = document.createElement( 'button' );
			closeBtn.type = 'button';
			closeBtn.className = 'blockshift-warn-popover-close';
			closeBtn.setAttribute( 'aria-label', 'Close' );
			closeBtn.textContent = '×';
			closeBtn.addEventListener( 'click', () =>
				this.closeWarningPopover()
			);
			hdr.appendChild( hTitle );
			hdr.appendChild( closeBtn );
			pop.appendChild( hdr );

			// Page name
			const pageName = createElement(
				'div',
				'blockshift-warn-popover-page',
				page.title
			);
			pop.appendChild( pageName );

			const body = createElement( 'div', 'blockshift-warn-popover-body' );
			let first = true;

			// Unsupported widgets section
			const unsupported = warnings.unsupportedWidgets || {};
			const unsupTypes = Object.keys( unsupported );
			if ( unsupTypes.length > 0 ) {
				if ( ! first ) {
					body.appendChild(
						createElement( 'hr', 'blockshift-warn-popover-divider' )
					);
				}
				first = false;
				const sec = createElement(
					'div',
					'blockshift-warn-popover-section'
				);
				const sTitle = createElement(
					'div',
					'blockshift-warn-popover-section-title blockshift-warn-popover-section-title--error'
				);
				sTitle.textContent =
					'⚠ ' +
					( this.strings.warnTitleUnsupported ||
						'Unsupported Widgets' );
				sec.appendChild( sTitle );
				const desc = createElement(
					'p',
					'blockshift-warn-popover-desc',
					this.strings.warnDescUnsupported ||
						'These widgets will become placeholder blocks after conversion.'
				);
				sec.appendChild( desc );
				const list = createElement( 'ul', 'blockshift-warn-popover-list' );
				unsupTypes.forEach( ( type ) => {
					const li = document.createElement( 'li' );
					li.className = 'blockshift-warn-popover-list-item';
					const code = document.createElement( 'code' );
					code.textContent = type;
					li.appendChild( code );
					li.appendChild(
						createElement(
							'span',
							'blockshift-warn-popover-count',
							'×' + unsupported[ type ]
						)
					);
					list.appendChild( li );
				} );
				sec.appendChild( list );
				body.appendChild( sec );
			}

			// Dynamic content section
			if ( warnings.hasDynamic ) {
				if ( ! first ) {
					body.appendChild(
						createElement( 'hr', 'blockshift-warn-popover-divider' )
					);
				}
				first = false;
				const sec = createElement(
					'div',
					'blockshift-warn-popover-section'
				);
				const sTitle = createElement(
					'div',
					'blockshift-warn-popover-section-title blockshift-warn-popover-section-title--info'
				);
				sTitle.textContent =
					'◎ ' +
					( this.strings.warnTitleDynamic || 'Dynamic Content' );
				sec.appendChild( sTitle );
				sec.appendChild(
					createElement(
						'p',
						'blockshift-warn-popover-desc',
						this.strings.warnDescDynamic ||
							'This page uses Elementor dynamic tags. Connections to external data will be lost — manual reconnection in Gutenberg is needed.'
					)
				);
				body.appendChild( sec );
			}

			// Animations section
			if ( warnings.hasAnimation ) {
				if ( ! first ) {
					body.appendChild(
						createElement( 'hr', 'blockshift-warn-popover-divider' )
					);
				}
				const sec = createElement(
					'div',
					'blockshift-warn-popover-section'
				);
				const sTitle = createElement(
					'div',
					'blockshift-warn-popover-section-title blockshift-warn-popover-section-title--warning'
				);
				sTitle.textContent =
					'✶ ' + ( this.strings.warnTitleAnimation || 'Animations' );
				sec.appendChild( sTitle );
				sec.appendChild(
					createElement(
						'p',
						'blockshift-warn-popover-desc',
						this.strings.warnDescAnimation ||
							'Entrance animations will not carry over to Gutenberg and must be re-applied manually.'
					)
				);
				body.appendChild( sec );
			}

			pop.appendChild( body );
			return pop;
		}

		// ── End compatibility warning popover ─────────────────────────────────

		render() {
			this.closeWarningPopover();
			this.root.innerHTML = '';
			if ( this.state.currentStep === 'intro' ) {
				this.root.appendChild( this.renderIntroStep() );
				return;
			}
			this.root.appendChild( this.renderHeader() );
			const notice = this.renderNotice();
			if ( notice ) {
				this.root.appendChild( notice );
			}

			let stepContent = null;
			switch ( this.state.currentStep ) {
				case 'mode':
					stepContent = this.renderModeStep();
					break;
				case 'theme':
					stepContent = this.renderThemeStep();
					break;
				case 'select':
					stepContent = this.renderSelectStep();
					break;
				case 'templates':
					stepContent = this.renderTemplatesStep();
					break;
				case 'conflicts':
					stepContent = this.renderConflictStep();
					break;
				case 'review':
					stepContent = this.renderReviewStep();
					break;
				case 'progress':
					stepContent = this.renderProgressStep();
					break;
				default:
					stepContent = createElement( 'div', null, '' );
			}

			if ( stepContent ) {
				this.root.appendChild( stepContent );
			}
		}
	}

	const wizard = new WizardApp( root, data );
	wizard.init();
} )( window, document );

/**
 * WP Sell Services - Service Creation Wizard
 *
 * Alpine.js component for the 6-step service creation wizard.
 *
 * @package WPSellServices
 * @since   1.0.0
 */

/* global wpssWizard, wp */

/**
 * Service Wizard Alpine.js Component
 *
 * @param {Object} existingData - Existing service data for editing.
 * @return {Object} Alpine.js component.
 */
function wpssServiceWizard(existingData = {}) {
	// Get limits from PHP (Free version defaults, Pro can override)
	const limits = wpssWizard.limits || {
		max_packages: 3,
		max_gallery: 4,
		max_videos: 1,
		max_extras: 3,
		max_faq: 5,
		max_requirements: 5,
		features: {}
	};

	return {
		// Current step
		currentStep: 'basic',

		// Step order: the chosen service type decides which steps apply.
		get steps() {
			const types = wpssWizard.serviceTypes || {};
			const type  = types[this.data.service_type] || types.fixed;

			return type && type.steps ? type.steps : ['basic', 'pricing', 'gallery', 'requirements', 'extras', 'review'];
		},

		// Completed steps tracking
		completedSteps: new Set(),

		// Loading states
		saving: false,
		publishing: false,
		fileUploading: false,
		fileError: '',

		// Active package tab
		activePackage: 'basic',

		// Validation errors
		validationErrors: [],
		errorFields: ['service_title', 'service_category', 'service_description', 'service_tags', 'wpss-wizard-main-image'],

		// Comparisons live here, not in the markup: a raw '>' in an attribute lets wptexturize treat the
		// rest of the attribute as text and curl its quotes on some themes (QA 10618363608).
		get titleOk() {
			return (this.data.title?.length || 0) >= wpssWizard.thresholds.title_length;
		},
		get descriptionOk() {
			return (this.data.description?.length || 0) >= wpssWizard.thresholds.description_length;
		},
		get hasErrors() {
			return this.validationErrors.length > 0;
		},

		// Has unsaved changes
		isDirty: false,

		// Debounce timer for save draft
		saveDraftDebounceTimer: null,

		// Wizard limits (from PHP, filterable by Pro)
		limits: limits,

		// Service data
		data: {
			service_type: 'fixed',
			product_file: null,
			title: '',
			description: '',
			category: '',
			subcategory: '',
			tags: '',
			packages: {
				basic: {
					enabled: true,
					name: 'Basic',
					description: '',
					price: '',
					delivery_time: '',
					revisions: '1',
					express_price: '',
					express_days: '',
					features: []
				},
				standard: {
					enabled: false,
					name: 'Standard',
					description: '',
					price: '',
					delivery_time: '',
					revisions: '2',
					express_price: '',
					express_days: '',
					features: []
				},
				premium: {
					enabled: false,
					name: 'Premium',
					description: '',
					price: '',
					delivery_time: '',
					revisions: '3',
					express_price: '',
					express_days: '',
					features: []
				}
			},
			gallery: {
				main: null,
				images: [],
				video: ''
			},
			requirements: [],
			extras: [],
			faqs: [],
			...existingData
		},

		/**
		 * Initialize the wizard.
		 */
		init() {
			/*
			 * A service saved before duplicates were refused can still carry the
			 * same attachment twice. Hydrating that straight into the x-for list
			 * reproduces the same duplicate-key crash on open, so the vendor could
			 * not edit their own service. Make the hydrated list unique first.
			 */
			this.data.gallery.images = this.data.gallery.images.filter(
				(image, index, all) => image && index === all.findIndex((other) => other && other.id === image.id)
			);

			// Mark steps as completed based on existing data
			if (existingData.id) {
				this.markCompletedSteps();
			}

			// Clear subcategory when parent category changes.
			this.$watch('data.category', (newVal, oldVal) => {
				if (oldVal !== undefined && newVal !== oldVal) {
					this.data.subcategory = '';
				}
			});

			// Watch for changes
			this.$watch('data', () => {
				this.isDirty = true;
				this.dropFixedErrors();
			}, { deep: true });

			// Warn on page leave if dirty
			window.addEventListener('beforeunload', (e) => {
				if (this.isDirty) {
					e.preventDefault();
					e.returnValue = wpssWizard.strings.unsavedChanges;
				}
			});
		},

		/**
		 * Mark steps as completed based on existing data.
		 */
		markCompletedSteps() {
			if (this.data.title && this.data.category && this.data.description) {
				this.completedSteps.add('basic');
			}
			if (this.isPackageValid('basic')) {
				this.completedSteps.add('pricing');
			}
			if (this.data.gallery.main) {
				this.completedSteps.add('gallery');
			}
			// Requirements, extras, and review are optional
		},

		/**
		 * Get subcategories for the currently selected parent category.
		 *
		 * Filters the pre-loaded categories data from window.wpssCategories
		 * to return only direct children of the selected category.
		 *
		 * @return {Array} Array of subcategory objects { id, name, parent }.
		 */
		getSubcategories() {
			const categories = window.wpssCategories || [];
			const parentId = parseInt(this.data.category, 10);

			if (!parentId) {
				return [];
			}

			return categories.filter(cat => cat.parent === parentId);
		},

		/**
		 * Check if a step is completed.
		 *
		 * @param {string} step - Step key.
		 * @return {boolean} Is completed.
		 */
		isStepCompleted(step) {
			return this.completedSteps.has(step);
		},

		/**
		 * Navigate to next step.
		 */
		nextStep() {
			const currentIndex = this.steps.indexOf(this.currentStep);

			if (currentIndex < this.steps.length - 1) {
				// Validate current step before proceeding
				if (this.validateStep(this.currentStep)) {
					this.completedSteps.add(this.currentStep);
					this.currentStep = this.steps[currentIndex + 1];
					this.scrollToTop();
				}
			}
		},

		/**
		 * Navigate to previous step.
		 */
		prevStep() {
			const currentIndex = this.steps.indexOf(this.currentStep);

			if (currentIndex > 0) {
				this.currentStep = this.steps[currentIndex - 1];
				this.scrollToTop();
			}
		},

		/**
		 * Navigate to specific step.
		 *
		 * @param {string} step - Step key.
		 */
		goToStep(step) {
			const targetIndex = this.steps.indexOf(step);
			const currentIndex = this.steps.indexOf(this.currentStep);

			// Allow going back or to completed steps
			if (targetIndex < currentIndex || this.completedSteps.has(step)) {
				this.currentStep = step;
				this.scrollToTop();
			}
		},

		/**
		 * Scroll to top of wizard.
		 */
		scrollToTop() {
			const wizard = document.getElementById('wpss-service-wizard');
			if (wizard) {
				wizard.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
		},

		/**
		 * What is still missing on a step.
		 *
		 * @param {string} step - Step key.
		 * @return {{errors: string[], fieldErrors: Object}} Messages, and the field id each belongs to.
		 */
		stepErrors(step) {
			const errors = [];
			const fieldErrors = {};

				switch (step) {
					case 'basic':
						const title = (this.data.title || '').trim();
						if (!title) {
							errors.push(wpssWizard.strings.validationTitle);
							fieldErrors['service_title'] = wpssWizard.strings.validationTitle;
						} else if (title.length < 10) {
							errors.push(wpssWizard.strings.validationTitleMin);
							fieldErrors['service_title'] = wpssWizard.strings.validationTitleMin;
						}
						if (!this.data.category) {
							errors.push(wpssWizard.strings.validationCat);
							fieldErrors['service_category'] = wpssWizard.strings.validationCat;
						}
					if (!this.data.description || this.data.description.length < 120) {
						errors.push(wpssWizard.strings.validationDesc);
						fieldErrors['service_description'] = wpssWizard.strings.validationDesc;
					}
					// The save paths cut the list to max_tags, so without this the
					// vendor typed six tags, continued, and the sixth was dropped
					// with nothing said.
					const maxTags = parseInt((wpssWizard.limits || {}).max_tags, 10) || 0;
					const tagCount = (this.data.tags || '')
						.split(',')
						.map((t) => t.trim())
						.filter((t) => t.length).length;
					if (maxTags > 0 && tagCount > maxTags) {
						errors.push(wpssWizard.strings.validationTags);
						fieldErrors['service_tags'] = wpssWizard.strings.validationTags;
					}
					break;

				case 'pricing':
					// Description is not required — vendors describe a tier via the
					// Features list (bullets sell better than prose).
					errors.push(...this.pricingErrors());
					break;

				case 'file':
					if (!this.data.product_file) {
						errors.push(wpssWizard.strings.validationFile);
					}
					break;

				case 'gallery':
					if (!this.data.gallery.main) {
						errors.push(wpssWizard.strings.validationImage);
						fieldErrors['wpss-wizard-main-image'] = wpssWizard.strings.validationImage;
					}
					break;

				case 'requirements':
					errors.push(...this.requirementsErrors());
					break;

				case 'extras':
					errors.push(...this.extrasErrors());
					break;
			}

			return { errors, fieldErrors };
		},

		/**
		 * Take away the messages the vendor has just answered. Never adds one: that waits for Continue.
		 */
		dropFixedErrors() {
			if (!this.validationErrors.length) {
				return;
			}

			const { errors, fieldErrors } = this.stepErrors(this.currentStep);
			this.validationErrors = this.validationErrors.filter((message) => errors.includes(message));

			if (typeof window.WpssFormError !== 'undefined') {
				this.errorFields.filter((id) => !fieldErrors[id]).forEach((id) => window.WpssFormError.clear(id));
				window.WpssFormError.summary(document.querySelector('.wpss-wizard__step[data-step="' + this.currentStep + '"]'), this.validationErrors);
			}
		},

		/**
		 * Validate a step.
		 *
		 * @param {string} step - Step key.
		 * @return {boolean} Is valid.
		 */
		validateStep(step) {
			const { errors, fieldErrors } = this.stepErrors(step);
			this.validationErrors = errors;

			// Apply errors via the wpss-form-error primitive — inline on each field
			// PLUS a summary at the top of the step body. Falls back gracefully if
			// the primitive script hasn't loaded yet (older builds, dev cache).
			if (typeof window.WpssFormError !== 'undefined') {
				// Clear all known fields first so we don't leave stale errors behind.
				this.errorFields.forEach((id) => {
					window.WpssFormError.clear(id);
				});

				// Apply current errors.
				Object.keys(fieldErrors).forEach((id) => {
					window.WpssFormError.show(id, fieldErrors[id]);
				});

				// Render or hide the form-level summary.
				const stepBody = document.querySelector('.wpss-wizard__step[data-step="' + step + '"]');
				window.WpssFormError.summary(stepBody, this.validationErrors);
			}

			if (this.validationErrors.length > 0) {
				// Scroll to first invalid field (or summary if none) so vendor sees
				// what to fix without hunting.
				this.$nextTick(() => {
					const stepBody = document.querySelector('.wpss-wizard__step[data-step="' + step + '"]');
					if (typeof window.WpssFormError !== 'undefined' && stepBody) {
						window.WpssFormError.scrollToFirst(stepBody);
					}
					// Fallback for environments without the primitive: scroll to summary.
					const summary = document.querySelector('.wpss-form-error-summary:not([hidden])');
					if (summary && (typeof window.WpssFormError === 'undefined' || !stepBody.querySelector('[aria-invalid="true"]'))) {
						summary.scrollIntoView({ behavior: 'smooth', block: 'center' });
					}
				});
				return false;
			}

			return true;
		},

		/**
		 * Check if a package is valid.
		 *
		 * @param {string} tier - Package tier.
		 * @return {boolean} Is valid.
		 */
		/**
		 * Re-draw Lucide icons after Alpine renders new rows.
		 *
		 * Lucide swaps [data-lucide] elements for <svg> once, on page load.
		 * Anything Alpine adds afterwards - a new extra, FAQ, requirement,
		 * deliverable or gallery image - kept its placeholder element, so the
		 * icon-only remove button rendered as an empty 40x40 box and looked
		 * like there was no way to remove the row at all.
		 */
		refreshIcons() {
			this.$nextTick(() => {
				if (window.lucide && typeof window.lucide.createIcons === 'function') {
					window.lucide.createIcons();
				}
			});
		},

		/**
		 * Validation messages for every tier the vendor actually offers.
		 *
		 * Shared by the Pricing step and by Publish so the two cannot drift:
		 * previously both looked at Basic only, so an enabled Standard or
		 * Premium with no price or delivery time sailed through both.
		 * Disabled tiers are skipped here and by isPackageValid.
		 *
		 * @return {Array} Validation messages, empty when every offered tier is complete.
		 */
		/**
		 * Errors for the requirements step: a row needs a question.
		 *
		 * @return {string[]} Validation messages.
		 */
		requirementsErrors() {
			const errors = [];

			// A row without a question is dropped on save, so say so here instead.
			(this.data.requirements || []).forEach((req, i) => {
				if (!(req.label || '').trim()) {
					errors.push(wpssWizard.strings.validationRequirementLabel.replace('%d', i + 1));
				}
			});

			return errors;
		},

		/**
		 * Errors on the Extras step.
		 *
		 * A package refuses an empty price; an extra silently turned one into a
		 * free add-on, so a vendor who left the field blank published
		 * 'Alpha +$0.00' and gave the work away. Named extras must carry a
		 * price, and a price must be a positive number - the same bar the
		 * pricing tiers are held to.
		 *
		 * @return {Array} Human-readable messages, empty when the step is valid.
		 */
		extrasErrors() {
			const errors = [];

			// Add-ons are hidden for a type that sells none, so they cannot block it either.
			if (!this.typeHasAddons()) {
				return errors;
			}

			(this.data.extras || []).forEach((extra, i) => {
				const title = (extra.title || '').trim();
				const raw   = extra.price;
				const price = parseFloat(raw);

				// An untouched blank row is not an error - it is simply unused.
				if ('' === title && (raw === '' || raw === null || typeof raw === 'undefined')) {
					return;
				}

				if ('' === title) {
					errors.push(wpssWizard.strings.validationExtraTitle.replace('%d', i + 1));
					return;
				}

				if (raw === '' || raw === null || typeof raw === 'undefined' || isNaN(price) || price <= 0) {
					errors.push(wpssWizard.strings.validationExtraPrice.replace('%s', title));
				}
			});

			return errors;
		},

		/**
		 * Whether the chosen service type sells paid add-ons.
		 *
		 * @return {boolean} True unless the type says otherwise.
		 */
		typeHasDelivery() {
			const type = (wpssWizard.serviceTypes || {})[this.data.service_type];

			return !type || false !== type.delivery;
		},

		/**
		 * Upload a digital product's file as its new version (REST, multipart).
		 * A new service is saved as a draft first, because the file belongs to it.
		 *
		 * @param {Event} event Change event of the file input.
		 */
		async uploadProductFile(event) {
			const input = event.target;
			const file  = input.files && input.files[0];

			if (!file) {
				return;
			}

			this.fileError     = '';
			this.fileUploading = true;

			try {
				const wizard = document.getElementById('wpss-service-wizard');

				if (!(parseInt(wizard.dataset.serviceId, 10) || 0)) {
					await this._doSaveDraft();
				}

				const serviceId = parseInt(wizard.dataset.serviceId, 10) || 0;

				if (!serviceId) {
					throw new Error(wpssWizard.strings.uploadFailed);
				}

				const body = new FormData();
				body.append('file', file);

				const response = await fetch(wpssWizard.restUrl + 'services/' + serviceId + '/file', {
					method: 'POST',
					headers: { 'X-WP-Nonce': wpssWizard.restNonce },
					credentials: 'same-origin',
					body
				});
				const result = await response.json();

				if (!response.ok) {
					throw new Error(result.message || wpssWizard.strings.uploadFailed);
				}

				this.data.product_file = result;
				this.refreshIcons();
			} catch (error) {
				this.fileError = error.message || wpssWizard.strings.uploadFailed;
			} finally {
				this.fileUploading = false;
				input.value        = '';
			}
		},

		/**
		 * A byte count as buyers read it.
		 *
		 * @param {number} bytes Size in bytes.
		 * @return {string} e.g. "2.4 MB".
		 */
		fileSizeLabel(bytes) {
			const units = ['B', 'KB', 'MB', 'GB'];
			let size    = Number(bytes) || 0;
			let unit    = 0;

			while (size >= 1024 && unit < units.length - 1) {
				size /= 1024;
				unit++;
			}

			return (unit ? size.toFixed(1) : size) + ' ' + units[unit];
		},

		typeHasAddons() {
			const type = (wpssWizard.serviceTypes || {})[this.data.service_type];

			return !type || false !== type.addons;
		},

		pricingErrors() {
			const errors = [];

			['basic', 'standard', 'premium'].forEach((tier) => {
				const pkg = this.data.packages[tier];

				if (tier !== 'basic' && !pkg.enabled) {
					return;
				}

				if (!pkg.name || !pkg.name.trim()) {
					errors.push(
						(wpssWizard.strings.validationPkgName || 'Package name is required for the %s package.').replace('%s', tier)
					);
				}

				if (!this.isPackageValid(tier)) {
					errors.push(
						tier === 'basic'
							? this.basicPriceError()
							: (wpssWizard.strings.validationPkgPrice || 'Set a price and delivery time for the %s package.').replace('%s', pkg.name || tier)
					);
				}
			});

			return errors;
		},

		isPackageValid(tier) {
			const pkg = this.data.packages[tier];

			if (tier !== 'basic' && !pkg.enabled) {
				return true; // Disabled packages are valid
			}

			const price = parseFloat(pkg.price);
			const deliveryTime = parseInt(pkg.delivery_time, 10);
			// Enforce the same minimum the server requires at Publish, so the
			// buyer can't Continue with $1–4.99 and only fail on the Publish AJAX.
			const minPrice = parseFloat(wpssWizard.minPrice) || 0;

			// A digital product is delivered when paid, so it has no delivery time to check.
			return !isNaN(price) && price > 0 && price >= minPrice && (!this.typeHasDelivery() || (!isNaN(deliveryTime) && deliveryTime > 0));
		},

		/**
		 * Pick the right Basic-package error: the currency-aware "at least $X"
		 * message when a price is below the minimum, the "set a price" prompt when
		 * there is none, and the delivery-time prompt when the price is fine.
		 *
		 * @return {string} Validation message.
		 */
		basicPriceError() {
			const basicPrice = parseFloat(this.data.packages.basic.price);
			const minPrice = parseFloat(wpssWizard.minPrice) || 0;

			if (!isNaN(basicPrice) && basicPrice > 0 && basicPrice < minPrice && wpssWizard.strings.validationPriceMin) {
				return wpssWizard.strings.validationPriceMin;
			}

			if (isNaN(basicPrice) || basicPrice <= 0) {
				return wpssWizard.strings.validationPrice;
			}

			return wpssWizard.strings.validationDelivery;
		},

		/**
		 * Enable an optional pricing tier (Standard or Premium) and switch to it.
		 *
		 * Replaces the previous "all 3 tabs visible from start" UX where vendors
		 * felt they had to fill all three. Now Basic is the default; Standard
		 * and Premium are opt-in via explicit "+ Add tier" buttons.
		 *
		 * @param {string} tier - Package tier ('standard' or 'premium').
		 */
		addTier(tier) {
			if (tier !== 'standard' && tier !== 'premium') {
				return;
			}
			this.data.packages[tier].enabled = true;
			this.activePackage = tier;
			this.refreshIcons();
		},

		/**
		 * Disable an optional pricing tier and switch focus back to Basic.
		 *
		 * Existing field values are preserved on the data object so the vendor
		 * can re-enable without losing their work, but server-side serialisation
		 * of disabled tiers is filtered out by isPackageValid.
		 *
		 * @param {string} tier - Package tier ('standard' or 'premium').
		 */
		removeTier(tier) {
			if (tier !== 'standard' && tier !== 'premium') {
				return;
			}
			this.data.packages[tier].enabled = false;
			if (this.activePackage === tier) {
				this.activePackage = 'basic';
			}
		},

		/**
		 * Add a feature to a package.
		 *
		 * @param {string} tier - Package tier.
		 */
		addFeature(tier) {
			this.data.packages[tier].features.push('');
			this.refreshIcons();
		},

		/**
		 * Remove a feature from a package.
		 *
		 * @param {string} tier  - Package tier.
		 * @param {number} index - Feature index.
		 */
		removeFeature(tier, index) {
			this.data.packages[tier].features.splice(index, 1);
		},

		/**
		 * Add a requirement.
		 */
		addRequirement() {
			// Check limit (-1 means unlimited)
			if (this.limits.max_requirements !== -1 && this.data.requirements.length >= this.limits.max_requirements) {
				this.showNotice(wpssWizard.strings.limitRequirements, 'error');
				return;
			}

			this.data.requirements.push({
				id: '',
				label: '',
				type: 'text',
				required: false,
				options: ''
			});
			this.refreshIcons();
		},

		/**
		 * Check if can add more requirements.
		 *
		 * @return {boolean} Can add more.
		 */
		canAddRequirement() {
			return this.limits.max_requirements === -1 || this.data.requirements.length < this.limits.max_requirements;
		},

		/**
		 * Remove a requirement.
		 *
		 * @param {number} index - Requirement index.
		 */
		removeRequirement(index) {
			var self = this;
			WPSS.showConfirm(wpssWizard.strings.confirmDelete, function() {
				self.data.requirements.splice(index, 1);
			}, { confirmText: (wpssWizard.strings && wpssWizard.strings.delete) || 'Delete' });
		},

		/**
		 * Add an extra.
		 */
		addExtra() {
			// Check limit (-1 means unlimited)
			if (this.limits.max_extras !== -1 && this.data.extras.length >= this.limits.max_extras) {
				this.showNotice(wpssWizard.strings.limitExtras, 'error');
				return;
			}

			this.data.extras.push({
				title: '',
				description: '',
				price: '',
				delivery_days_extra: 0,
				field_type: 'checkbox',
				price_type: 'flat',
				options: '',
				min_quantity: 1,
				max_quantity: 10,
				is_required: false
			});
			this.refreshIcons();
		},

		/**
		 * Check if can add more extras.
		 *
		 * @return {boolean} Can add more.
		 */
		canAddExtra() {
			return this.limits.max_extras === -1 || this.data.extras.length < this.limits.max_extras;
		},

		/**
		 * Remove an extra.
		 *
		 * @param {number} index - Extra index.
		 */
		removeExtra(index) {
			var self = this;
			WPSS.showConfirm(wpssWizard.strings.confirmDelete, function() {
				self.data.extras.splice(index, 1);
			}, { confirmText: (wpssWizard.strings && wpssWizard.strings.delete) || 'Delete' });
		},

		/**
		 * Add a FAQ.
		 */
		addFaq() {
			// Check limit (-1 means unlimited)
			if (this.limits.max_faq !== -1 && this.data.faqs.length >= this.limits.max_faq) {
				this.showNotice(wpssWizard.strings.limitFaq, 'error');
				return;
			}

			this.data.faqs.push({
				question: '',
				answer: ''
			});
			this.refreshIcons();
		},

		/**
		 * Check if can add more FAQs.
		 *
		 * @return {boolean} Can add more.
		 */
		canAddFaq() {
			return this.limits.max_faq === -1 || this.data.faqs.length < this.limits.max_faq;
		},

		/**
		 * Remove a FAQ.
		 *
		 * @param {number} index - FAQ index.
		 */
		removeFaq(index) {
			var self = this;
			WPSS.showConfirm(wpssWizard.strings.confirmDelete, function() {
				self.data.faqs.splice(index, 1);
			}, { confirmText: (wpssWizard.strings && wpssWizard.strings.delete) || 'Delete' });
		},

		/**
		 * Open WordPress media uploader.
		 *
		 * @param {string} type - 'main' or 'images'.
		 */
		openMediaUploader(type) {
			// Check gallery limit before opening uploader for additional images
			if (type === 'images') {
				if (this.limits.max_gallery !== -1 && this.data.gallery.images.length >= this.limits.max_gallery) {
					this.showNotice(wpssWizard.strings.limitGallery, 'error');
					return;
				}
			}

			const frame = wp.media({
				title: type === 'main' ? ((wpssWizard.strings && wpssWizard.strings.selectMainImage) || 'Select main image') : ((wpssWizard.strings && wpssWizard.strings.addGalleryImage) || 'Add gallery image'),
				multiple: false,
				library: {
					type: 'image'
				}
			});

			frame.on('select', () => {
				const attachment = frame.state().get('selection').first().toJSON();

				if (type === 'main') {
					this.data.gallery.main = {
						id: attachment.id,
						url: attachment.sizes.medium ? attachment.sizes.medium.url : attachment.url
					};
					// The main tile's remove button is drawn by Alpine after load.
					this.refreshIcons();
				} else if (type === 'images') {
					// The gallery strip is keyed on image.id. The same attachment
					// twice means the same key twice, which breaks Alpine's x-for
					// reconciliation outright - it throws and leaves orphaned empty
					// tiles where the duplicate should be. A gallery holding one
					// picture twice is never what a vendor wants anyway, and on the
					// free tier it would burn one of only four slots, so refuse it
					// and say why.
					if (this.data.gallery.images.some((image) => image.id === attachment.id)) {
						this.showNotice(wpssWizard.strings.duplicateImage, 'error');
						return;
					}

					const maxGallery = this.limits.max_gallery;
					if (maxGallery === -1 || this.data.gallery.images.length < maxGallery) {
						this.data.gallery.images.push({
							id: attachment.id,
							url: attachment.sizes.medium ? attachment.sizes.medium.url : attachment.url
						});
						// Lucide hydrates once at page load, so the new tile's remove
						// button would keep its raw <i data-lucide> placeholder and read
						// as an empty, broken box. Every sibling add-method already does
						// this; the gallery path was the one that did not.
						this.refreshIcons();
					}
				}

				this.isDirty = true;
			});

			frame.open();
		},

		/**
		 * Check if can add more gallery images.
		 *
		 * @return {boolean} Can add more.
		 */
		canAddGalleryImage() {
			return this.limits.max_gallery === -1 || this.data.gallery.images.length < this.limits.max_gallery;
		},

		/**
		 * Remove a gallery item.
		 *
		 * @param {string} type  - 'main' or 'images'.
		 * @param {number} index - Index for images array.
		 */
		removeGalleryItem(type, index = null) {
			if (type === 'main') {
				this.data.gallery.main = null;
			} else if (type === 'images' && index !== null) {
				this.data.gallery.images.splice(index, 1);
			}
			// Removing the main image brings back the upload placeholder, whose icon Alpine re-adds raw.
			this.refreshIcons();
		},

		/**
		 * Save draft via AJAX with debouncing.
		 *
		 * Uses debouncing to prevent race conditions from rapid clicks.
		 * Only the last click within 300ms will trigger the actual save.
		 */
		saveDraft() {
			// Clear any pending debounce timer.
			if (this.saveDraftDebounceTimer) {
				clearTimeout(this.saveDraftDebounceTimer);
			}

			// Debounce: wait 300ms before actually saving.
			this.saveDraftDebounceTimer = setTimeout(() => {
				this._doSaveDraft();
			}, 300);
		},

		/**
		 * Internal save draft implementation.
		 * Called after debounce delay.
		 */
		async _doSaveDraft() {
			// Prevent concurrent saves.
			if (this.saving) {
				return;
			}
			this.saving = true;

			// Drive the autosave indicator pill via the WpssAutosave primitive.
			// Vendor sees: "Saving…" (grey) → "Saved" (green, auto-fades) or "Save failed" (red).
			const autosaveSelector = '#wpss-wizard-autosave';
			if (typeof window.WpssAutosave !== 'undefined') {
				window.WpssAutosave.set(autosaveSelector, 'saving');
			}

			try {
				const serviceId = parseInt(document.getElementById('wpss-service-wizard').dataset.serviceId, 10) || 0;
				const formData = new FormData();

				formData.append('action', 'wpss_wizard_save_draft');
				formData.append('nonce', wpssWizard.nonce);
				formData.append('service_id', serviceId);
				formData.append('data', JSON.stringify(this.data));

				const response = await fetch(wpssWizard.ajaxUrl, {
					method: 'POST',
					body: formData
				});

				const result = await response.json();

				if (result.success) {
					this.isDirty = false;

					// Update service ID if new
					if (result.data.service_id && !serviceId) {
						document.getElementById('wpss-service-wizard').dataset.serviceId = result.data.service_id;

						// Update URL without reload
						const url = new URL(window.location);
						url.searchParams.set('id', result.data.service_id);
						window.history.replaceState({}, '', url);
					}

					if (typeof window.WpssAutosave !== 'undefined') {
						window.WpssAutosave.set(autosaveSelector, 'saved');
					}
				} else {
					if (typeof window.WpssAutosave !== 'undefined') {
						window.WpssAutosave.set(autosaveSelector, 'error');
					}
					// Surface the actual error reason to the user via the toast (server
					// errors are different from autosave-pill state — they need text).
					this.showNotice(result.data.message || wpssWizard.strings.error, 'error');
				}
			} catch (error) {
				console.error('Save draft error:', error);
				if (typeof window.WpssAutosave !== 'undefined') {
					window.WpssAutosave.set(autosaveSelector, 'error');
				}
				this.showNotice(wpssWizard.strings.error, 'error');
			} finally {
				this.saving = false;
			}
		},

		/**
		 * Publish service via AJAX.
		 */
		async publishService() {
			if (this.publishing) {
				return;
			}

			this.publishing = true;

			// Validate all required fields
			this.validationErrors = [];

			const title = (this.data.title || '').trim();
			if (!title) {
				this.validationErrors.push(wpssWizard.strings.validationTitle);
			} else if (title.length < 10) {
				this.validationErrors.push(wpssWizard.strings.validationTitleMin);
			}
			if (!this.data.category) {
				this.validationErrors.push(wpssWizard.strings.validationCat);
			}
			if (!this.data.description || this.data.description.length < 120) {
				this.validationErrors.push(wpssWizard.strings.validationDesc);
			}
			this.validationErrors.push(...this.pricingErrors());
			if (!this.data.gallery.main) {
				this.validationErrors.push(wpssWizard.strings.validationImage);
			}

			if (this.validationErrors.length > 0) {
				this.publishing = false;
				return;
			}

			try {
				const serviceId = parseInt(document.getElementById('wpss-service-wizard').dataset.serviceId, 10) || 0;
				const formData = new FormData();

				formData.append('action', 'wpss_wizard_publish');
				formData.append('nonce', wpssWizard.nonce);
				formData.append('service_id', serviceId);
				formData.append('data', JSON.stringify(this.data));

				const response = await fetch(wpssWizard.ajaxUrl, {
					method: 'POST',
					body: formData
				});

				const result = await response.json();

				if (result.success) {
					this.isDirty = false;
					this.showNotice(result.data.message, 'success');

					// Update service ID on the DOM so any unexpected re-trigger
					// updates the existing post instead of creating a duplicate.
					if (result.data.service_id) {
						document.getElementById('wpss-service-wizard').dataset.serviceId = result.data.service_id;
					}

					// Keep publishing=true intentionally. Do NOT re-enable the button
					// during the redirect delay — that was causing duplicate services.
					setTimeout(() => {
						window.location.href = result.data.redirect_url;
					}, 1500);
					return;
				} else {
					if (result.data.errors) {
						this.validationErrors = result.data.errors;
					}
					this.showNotice(result.data.message || wpssWizard.strings.error, 'error');
				}
			} catch (error) {
				console.error('Publish error:', error);
				this.showNotice(wpssWizard.strings.error, 'error');
			}

			// Only re-enable on failure so vendor can retry.
			// On success we return early above, keeping publishing=true until redirect.
			this.publishing = false;
		},

		/**
		 * Show a temporary notice.
		 *
		 * @param {string} message - Notice message.
		 * @param {string} type    - 'success' or 'error'.
		 */
		showNotice(message, type = 'success') {
			// The shared toast: above the admin bar, logical inset for RTL,
			// themed colours, and the right live-region role per type.
			window.wpssToast(message, type);
		}
	};
}

// Expose globally for x-data="wpssServiceWizard({})" syntax.
// This script loads BEFORE Alpine (without defer), so the function
// is available when Alpine auto-initializes with defer.
window.wpssServiceWizard = wpssServiceWizard;

// Also register with Alpine.data() for component-style usage.
document.addEventListener('alpine:init', () => {
	Alpine.data('wpssServiceWizard', wpssServiceWizard);
});

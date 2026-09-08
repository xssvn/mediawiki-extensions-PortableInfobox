(function (window, $) {
	'use strict';

	function activateTab($tab) {
		var $tabsList = $tab.closest('.wds-tabs, .pi-section-navigation, .pi-media-collection-tabs'),
			$wrapper = $tabsList.closest('.wds-tabs__wrapper, .pi-panel-scroll-wrapper, .pi-media-collection'),
			$tabber = $wrapper.parent(),
			index = $tab.index(),
			tabId = $tab.attr('data-pi-tab'),
			dataRef = $tab.attr('data-ref');

		$tabsList.children()
			.removeClass('wds-is-current pi-section-active current')
			.attr('aria-selected', 'false');

		$tab
			.addClass('wds-is-current pi-section-active current')
			.attr('aria-selected', 'true');

		var $contents = $tabber.children('.wds-tab__content, .pi-section-content, .pi-media-collection-tab-content');
		if (!$contents.length) {
			$contents = $tabber.find('.pi-section-contents').children('.pi-section-content');
		}

		$contents.removeClass('wds-is-current pi-section-active current');

		var $targetContent;
		if (tabId) {
			$targetContent = $contents.filter('#' + tabId);
		}
		if (!$targetContent || !$targetContent.length) {
			if (tabId) {
				$targetContent = $tabber.find('#' + tabId);
			}
		}
		if (!$targetContent || !$targetContent.length) {
			if (dataRef !== undefined && dataRef !== false) {
				$targetContent = $contents.filter('[data-ref="' + dataRef + '"]');
			}
		}
		if (!$targetContent || !$targetContent.length) {
			$targetContent = $contents.eq(index);
		}

		$targetContent.addClass('wds-is-current pi-section-active current');

		// lazy-loaded images in the newly visible tab only load on scroll
		$(window).trigger('scroll');
	}

	function updateTabArrows(wrapper) {
		var tabs = wrapper.querySelector('.wds-tabs'),
			left = wrapper.querySelector('.wds-tabs__arrow-left'),
			right = wrapper.querySelector('.wds-tabs__arrow-right'),
			overflow;

		if (!tabs || !left || !right) {
			return;
		}

		overflow = tabs.scrollWidth > tabs.clientWidth + 1;
		if (overflow !== wrapper.classList.contains('wds-is-scrollable')) {
			wrapper.classList.toggle('wds-is-scrollable', overflow);
			overflow = tabs.scrollWidth > tabs.clientWidth + 1;
			wrapper.classList.toggle('wds-is-scrollable', overflow);
		}

		left.classList.toggle('wds-is-disabled', !overflow || tabs.scrollLeft <= 1);
		right.classList.toggle(
			'wds-is-disabled',
			!overflow || tabs.scrollLeft + tabs.clientWidth >= tabs.scrollWidth - 1
		);
	}

	function initTabArrows(wrapper) {
		var tabs;

		if (wrapper.dataset.piTabsInit) {
			updateTabArrows(wrapper);
			return;
		}

		tabs = wrapper.querySelector('.wds-tabs');
		if (!tabs) {
			return;
		}

		wrapper.dataset.piTabsInit = '1';
		updateTabArrows(wrapper);

		tabs.addEventListener('scroll', function () {
			updateTabArrows(wrapper);
		});

		if (window.ResizeObserver) {
			new ResizeObserver(function () {
				updateTabArrows(wrapper);
			}).observe(wrapper);
		}
	}

	function init($content) {
		$content.on(
			'click',
			'.portable-infobox .wds-tabs__tab, .portable-infobox .pi-section-tab, .portable-infobox .pi-tab-link',
			function (e) {
				e.preventDefault();
				activateTab($(this));
			}
		);

		$content.on(
			'keydown',
			'.portable-infobox .wds-tabs__tab, .portable-infobox .pi-section-tab, .portable-infobox .pi-tab-link',
			function (e) {
				if (e.key === 'Enter' || e.key === ' ') {
					e.preventDefault();
					activateTab($(this));
				}
			}
		);

		$content.find('.portable-infobox .wds-tabs__wrapper').each(function () {
			initTabArrows(this);
		});

		$content.on('click', '.portable-infobox .wds-tabs__arrow-left', function () {
			var tabsEl = $(this).siblings('.wds-tabs')[0];
			if (tabsEl) {
				if (tabsEl.scrollBy) {
					tabsEl.scrollBy({ left: -100, behavior: 'smooth' });
				} else {
					tabsEl.scrollLeft -= 100;
				}
			}
		});

		$content.on('click', '.portable-infobox .wds-tabs__arrow-right', function () {
			var tabsEl = $(this).siblings('.wds-tabs')[0];
			if (tabsEl) {
				if (tabsEl.scrollBy) {
					tabsEl.scrollBy({ left: 100, behavior: 'smooth' });
				} else {
					tabsEl.scrollLeft += 100;
				}
			}
		});

		$content.on('click', '.portable-infobox .pi-collapse .pi-header:first-child', function () {
			var $group = $(this).closest('.pi-collapse');
			$group.toggleClass('pi-collapse-closed');
			$(window).trigger('scroll');
		});
	}

	mw.hook('wikipage.content').add(function ($content) {
		init($content);
	});
})(window, jQuery);

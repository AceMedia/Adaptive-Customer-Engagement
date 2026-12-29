/**
 * Whether this visitor has agreed to be tracked, asked of whichever cookie banner the site has.
 * With no banner to ask, the answer is no, unless the site says it handles consent itself.
 */
const settings = () => window.ACEFrontendConfig?.tracking || {};

export function trackingRefusedByBrowser() {
	// Global Privacy Control is a legal opt-out in some places, so it is honoured whatever the Do Not Track setting says.
	return navigator.globalPrivacyControl === true || (!!settings().respect_dnt && (navigator.doNotTrack === '1' || window.doNotTrack === '1'));
}

export function trackingAllowed() {
	if (trackingRefusedByBrowser()) {
		return false;
	}
	if (settings().consent === 'site') {
		return true;
	}
	const category = settings().consent_category || 'analytics';
	if (typeof window.aceConsent?.has === 'function') {
		return !!window.aceConsent.has(category);
	}
	if (typeof window.getCkyConsent === 'function') {
		const answer = window.getCkyConsent();
		return !!(answer?.isUserActionCompleted && answer.categories?.[category === 'marketing' ? 'advertisement' : category]);
	}
	// With no consent type set, the WP Consent API says yes to everything, which is not an answer.
	if (typeof window.wp_has_consent === 'function' && (window.wp_consent_type || window.wp_fallback_consent_type)) {
		return !!window.wp_has_consent(category === 'analytics' ? 'statistics' : category);
	}
	return false;
}

/** True once the visitor has accepted; "region" where tracking is allowed until they refuse and they have not answered. */
export function consentGiven() {
	return window.aceConsent?.rule === 'optout' && !window.aceConsent.answered ? 'region' : true;
}

/** Whether the answer is still on its way, so nothing should be decided or cleared yet. */
export function consentPending() {
	return window.aceConsent?.pending === true && !trackingRefusedByBrowser();
}

/** Lasting storage for a visitor who agreed, this tab's for one who has not. */
export function visitorStorage() {
	return trackingAllowed() ? window.localStorage : window.sessionStorage;
}

/** Calls back whenever the visitor's choice may have changed. */
export function onConsentChange(callback) {
	['ace:consent', 'cookieyes_consent_update', 'wp_listen_for_consent_change', 'wp_consent_type_defined'].forEach((name) => document.addEventListener(name, () => window.setTimeout(callback, 0)));
	window.addEventListener('load', callback);
}

/** Removes what tracking stored, on this host and its parent domains. */
export function forgetVisitor(cookies, stored) {
	const parts = window.location.hostname.split('.');
	const domains = ['', ...parts.slice(0, -1).map((part, index) => `; domain=.${parts.slice(index).join('.')}`)];
	cookies.forEach((name) => domains.forEach((domain) => {
		document.cookie = `${name}=; path=/; max-age=0; SameSite=Lax${domain}`;
	}));
	try {
		Object.keys(window.localStorage || {}).filter((name) => stored.includes(name) || name.startsWith('ace_ai_')).forEach((name) => window.localStorage.removeItem(name));
	} catch (error) {
		// Storage is blocked, so there is nothing to remove.
	}
}

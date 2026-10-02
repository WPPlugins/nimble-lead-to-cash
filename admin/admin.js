/* Lead to Cash settings screen: keep the economic profile in sync with the locale. */
(() => {
	const locale = document.getElementById('nimble-ltc-locale');
	const currency = document.getElementById('nimble-ltc-currency');
	const vat = document.getElementById('nimble-ltc-vat');
	const profileCurrency = document.getElementById('nimble-ltc-profile-currency');
	const profileVat = document.getElementById('nimble-ltc-profile-vat');
	if (!locale || !currency || !vat) return;
	const syncEconomicProfile = () => {
		const isDanish = locale.value === 'da_DK';
		if (isDanish) {
			currency.value = 'DKK';
			vat.value = '25';
		}
		currency.disabled = isDanish;
		vat.disabled = isDanish;
		if (profileCurrency) profileCurrency.textContent = currency.value;
		if (profileVat) profileVat.textContent = `${vat.value}%`;
	};
	locale.addEventListener('change', syncEconomicProfile);
	currency.addEventListener('change', () => {
		if (profileCurrency) profileCurrency.textContent = currency.value;
	});
	vat.addEventListener('change', () => {
		if (profileVat) profileVat.textContent = `${vat.value}%`;
	});
	syncEconomicProfile();
})();

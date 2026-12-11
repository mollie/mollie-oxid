function isApplePayAvailable() {
    try {
        return window.ApplePaySession && window.ApplePaySession.canMakePayments();
    } catch (error) {
        console.warn('Apple Pay could not be initialized:', error);
    }
    return false;
}

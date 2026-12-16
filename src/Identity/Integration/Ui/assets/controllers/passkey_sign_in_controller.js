/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { Controller } from '@hotwired/stimulus';

const bytes = (base64url) => Uint8Array.from(atob(base64url.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));
const base64url = (buffer) => btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

/**
 * Sign in with a passkey (ADR 0059). When the page opens, the browser is asked
 * for a passkey with conditional mediation, so it offers the person's passkeys
 * in the e-mail field's autofill (autocomplete="username webauthn"); the button
 * asks in a dialog of the browser instead. Either way the person picks a
 * passkey and verifies themselves on the device, and the answer is posted to
 * the sign-in, which reloads this page with a message when it fails. Each ask
 * gets fresh options from the server, so only the latest can finish.
 *
 *     <div data-controller="passkey-sign-in" data-passkey-sign-in-options-url-value="/login/passkey/options">
 *         <button data-passkey-sign-in-target="button" data-action="passkey-sign-in#start" hidden>
 *         <input type="checkbox" name="_remember_me" data-passkey-sign-in-target="remember">
 *         <form data-passkey-sign-in-target="form"><input name="credential" data-passkey-sign-in-target="credential">
 *             <input type="hidden" name="_remember_me" disabled data-passkey-sign-in-target="rememberCopy">
 */
export default class extends Controller {
    static targets = ['button', 'form', 'credential', 'error', 'remember', 'rememberCopy'];

    static values = { optionsUrl: String, cancelled: String };

    async connect() {
        if (!window.PublicKeyCredential || !navigator.credentials) {
            return;
        }
        this.buttonTargets.forEach((button) => {
            button.hidden = false;
        });
        if (typeof PublicKeyCredential.isConditionalMediationAvailable === 'function' && (await PublicKeyCredential.isConditionalMediationAvailable())) {
            this.ask('conditional');
        }
    }

    disconnect() {
        this.abort();
    }

    start(event) {
        event.preventDefault();
        this.ask('required');
    }

    async ask(mediation) {
        // The browser takes one request at a time: the autofill ask must have ended before the button's starts.
        const previous = this.pending;
        this.abort();
        if (previous) {
            await previous.settled;
        }
        const controller = new AbortController();
        let settle;
        this.pending = { controller, settled: new Promise((resolve) => { settle = resolve; }) };
        let credential;
        try {
            const response = await fetch(this.optionsUrlValue, { method: 'POST', headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) {
                throw new Error(`The passkey options answered ${response.status}.`);
            }
            const options = await response.json();
            credential = await navigator.credentials.get({ publicKey: this.requestOptions(options), mediation: mediation === 'conditional' ? 'conditional' : undefined, signal: controller.signal });
        } catch (error) {
            // An autofill ask that the button replaced is aborted on purpose; the person sees nothing of it.
            if (mediation !== 'conditional' && !controller.signal.aborted) {
                this.show(this.cancelledValue);
            }
            return;
        } finally {
            settle();
            if (this.pending?.controller === controller) {
                this.pending = null;
            }
        }
        if (!credential) {
            return;
        }
        this.credentialTarget.value = JSON.stringify(this.toJSON(credential));
        this.keepSignedIn();
        this.formTarget.requestSubmit();
    }

    /**
     * Keep me signed in lives in the password's form; the passkey's form sends it too when it is ticked.
     */
    keepSignedIn() {
        if (!this.hasRememberTarget || !this.hasRememberCopyTarget) {
            return;
        }
        this.rememberCopyTarget.value = '1';
        this.rememberCopyTarget.disabled = !this.rememberTarget.checked;
    }

    abort() {
        this.pending?.controller.abort();
    }

    requestOptions(options) {
        if (typeof PublicKeyCredential.parseRequestOptionsFromJSON === 'function') {
            return PublicKeyCredential.parseRequestOptionsFromJSON(options);
        }
        return {
            ...options,
            challenge: bytes(options.challenge),
            allowCredentials: (options.allowCredentials || []).map((c) => ({ ...c, id: bytes(c.id) })),
        };
    }

    toJSON(credential) {
        if (typeof credential.toJSON === 'function') {
            return credential.toJSON();
        }
        const response = credential.response;
        return {
            id: credential.id,
            rawId: base64url(credential.rawId),
            type: credential.type,
            authenticatorAttachment: credential.authenticatorAttachment || undefined,
            response: {
                clientDataJSON: base64url(response.clientDataJSON),
                authenticatorData: base64url(response.authenticatorData),
                signature: base64url(response.signature),
                userHandle: response.userHandle ? base64url(response.userHandle) : null,
            },
            clientExtensionResults: credential.getClientExtensionResults(),
        };
    }

    show(message) {
        if (this.hasErrorTarget) {
            (this.errorTarget.querySelector('div') || this.errorTarget).textContent = message;
            this.errorTarget.hidden = false;
        }
    }
}

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { Controller } from '@hotwired/stimulus';

const bytes = (base64url) => Uint8Array.from(atob(base64url.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));
const base64url = (buffer) => btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

/**
 * Add a passkey (ADR 0059): on submit the browser creates the passkey with the
 * options the server made when the dialog opened, and the form is sent with
 * the answer in its credential field. The person verifies themselves on their
 * device; nothing leaves it but the public key. A browser without passkeys,
 * or a person who cancels, gets a message and the form stays.
 *
 *     <form data-controller="passkey-create" data-passkey-create-options-value="{…}">
 *         <input type="hidden" name="credential" data-passkey-create-target="credential">
 */
export default class extends Controller {
    static targets = ['credential', 'error', 'name'];

    static values = { options: String, unsupported: String, cancelled: String };

    connect() {
        this.submitting = this.submit.bind(this);
        this.element.addEventListener('submit', this.submitting);
    }

    disconnect() {
        this.element.removeEventListener('submit', this.submitting);
    }

    async submit(event) {
        // With the answer in, or without a name, the form goes as any other: a missing name comes
        // back from the server marked on its field, before the browser is asked for anything.
        if (this.credentialTarget.value !== '' || (this.hasNameTarget && this.nameTarget.value.trim() === '')) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        if (!window.PublicKeyCredential || !navigator.credentials) {
            this.show(this.unsupportedValue);
            return;
        }
        let credential;
        try {
            credential = await navigator.credentials.create({ publicKey: this.creationOptions() });
        } catch {
            // NotAllowedError when the person cancels or the time runs out, InvalidStateError when
            // this authenticator holds a passkey of theirs already: the browser has told them which.
            this.show(this.cancelledValue);
            return;
        }
        if (!credential) {
            this.show(this.cancelledValue);
            return;
        }
        this.credentialTarget.value = JSON.stringify(this.toJSON(credential));
        this.element.requestSubmit();
    }

    creationOptions() {
        const options = JSON.parse(this.optionsValue);
        if (typeof PublicKeyCredential.parseCreationOptionsFromJSON === 'function') {
            return PublicKeyCredential.parseCreationOptionsFromJSON(options);
        }
        return {
            ...options,
            challenge: bytes(options.challenge),
            user: { ...options.user, id: bytes(options.user.id) },
            excludeCredentials: (options.excludeCredentials || []).map((c) => ({ ...c, id: bytes(c.id) })),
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
                attestationObject: base64url(response.attestationObject),
                transports: typeof response.getTransports === 'function' ? response.getTransports() : [],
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

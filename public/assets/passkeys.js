/*
 * Passkeys (WebAuthn) for newsroom sign-in. Progressive: the passkey forms stay hidden unless the browser supports
 * passkeys; password and code sign-in always work without this file.
 * The server sends options as JSON with binary fields in base64url; the browser's answer goes back the same way.
 */
(function () {
  if (!window.PublicKeyCredential || !navigator.credentials || !window.fetch) return;

  function toBuffer(value) {
    var base64 = value.replace(/-/g, '+').replace(/_/g, '/');
    while (base64.length % 4) base64 += '=';
    var binary = atob(base64);
    var bytes = new Uint8Array(binary.length);
    for (var i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
    return bytes.buffer;
  }

  function toBase64url(buffer) {
    var bytes = new Uint8Array(buffer);
    var binary = '';
    for (var i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i]);
    return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  function descriptors(list) {
    return (list || []).map(function (d) { return { type: d.type, id: toBuffer(d.id), transports: d.transports }; });
  }

  function encode(credential) {
    var r = credential.response;
    var response = { clientDataJSON: toBase64url(r.clientDataJSON) };
    if (r.attestationObject) {
      response.attestationObject = toBase64url(r.attestationObject);
      if (typeof r.getTransports === 'function') response.transports = r.getTransports();
    } else {
      response.authenticatorData = toBase64url(r.authenticatorData);
      response.signature = toBase64url(r.signature);
      if (r.userHandle) response.userHandle = toBase64url(r.userHandle);
    }
    return JSON.stringify({ id: credential.id, rawId: toBase64url(credential.rawId), type: credential.type, response: response });
  }

  function post(url, form, body) {
    body._token = form.querySelector('input[name="_token"]').value;
    return fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (response.ok) return data;
        if (response.status === 419) throw new Error('This page has expired. Reload it and try again.');
        var errors = data.errors ? Object.keys(data.errors).map(function (k) { return data.errors[k][0]; }) : [];
        throw new Error(errors[0] || data.message || 'Something went wrong. Try again.');
      });
    });
  }

  function cancelled(error) {
    return error && (error.name === 'NotAllowedError' || error.name === 'AbortError');
  }

  function setup(form, run) {
    var status = form.querySelector('[data-passkey-status]');
    var button = form.querySelector('button');
    var say = function (text) { status.hidden = !text; status.textContent = text; };
    form.hidden = false;
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      button.disabled = true;
      say('Follow the prompt from your device…');
      run(form, say).catch(function (error) {
        say(cancelled(error) ? 'The passkey prompt was closed. Try again when you are ready.' : error.message);
      }).then(function () { button.disabled = false; });
    });
  }

  // Sign in (no password) and the second step after the password.
  document.querySelectorAll('[data-passkey-login]').forEach(function (form) {
    setup(form, function (form) {
      return post(form.getAttribute('data-options-url'), form, {}).then(function (o) {
        return navigator.credentials.get({ publicKey: {
          challenge: toBuffer(o.challenge), rpId: o.rpId, timeout: o.timeout,
          userVerification: o.userVerification, allowCredentials: descriptors(o.allowCredentials)
        } });
      }).then(function (credential) {
        return post(form.getAttribute('data-verify-url'), form, { credential: encode(credential) });
      }).then(function (data) { window.location.assign(data.redirect); });
    });
  });

  // Add a passkey (My account).
  document.querySelectorAll('[data-passkey-register]').forEach(function (form) {
    var unsupported = document.querySelector('[data-passkey-unsupported]');
    if (unsupported) unsupported.hidden = true;
    setup(form, function (form, say) {
      var password = form.querySelector('input[name="current_password"]');
      var code = form.querySelector('input[name="code"]');
      return post(form.getAttribute('data-options-url'), form, { current_password: password.value, code: code.value }).then(function (o) {
        password.value = '';
        code.value = '';
        return navigator.credentials.create({ publicKey: {
          rp: o.rp, timeout: o.timeout, attestation: o.attestation, challenge: toBuffer(o.challenge),
          user: { id: toBuffer(o.user.id), name: o.user.name, displayName: o.user.displayName },
          pubKeyCredParams: o.pubKeyCredParams, authenticatorSelection: o.authenticatorSelection,
          excludeCredentials: descriptors(o.excludeCredentials)
        } });
      }).then(function (credential) {
        return post(form.getAttribute('data-store-url'), form, { credential: encode(credential), name: form.querySelector('input[name="name"]').value });
      }).then(function (data) {
        say(data.message);
        window.setTimeout(function () { window.location.reload(); }, 1200);
      });
    });
  });
})();

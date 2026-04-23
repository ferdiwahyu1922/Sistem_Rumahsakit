(() => {
  'use strict';

  // Mode sekarang: multi-step server-side (index.php?step=...)
  // Script ini dibuat aman: tidak error jika elemen SPA lama tidak ada.
  const regPass = document.getElementById('regPass');
  const regPass2 = document.getElementById('regPass2');
  const regRequest = document.getElementById('regRequest');
  const regRequestNoteGroup = document.getElementById('regRequestNoteGroup');
  const regRequestNote = document.getElementById('regRequestNote');

  const validatePasswordMatch = () => {
    if (!regPass || !regPass2) return;
    const bothFilled = regPass.value !== '' && regPass2.value !== '';
    const same = regPass.value === regPass2.value;
    regPass2.setCustomValidity(bothFilled && !same ? 'Ulangi kata sandi harus sama.' : '');
  };

  if (regPass && regPass2) {
    regPass.addEventListener('input', validatePasswordMatch);
    regPass2.addEventListener('input', validatePasswordMatch);
    regPass.closest('form')?.addEventListener('submit', validatePasswordMatch);
  }

  const updateRequestNoteVisibility = () => {
    if (!regRequest || !regRequestNoteGroup) return;
    const show = regRequest.value === 'lain lain';
    regRequestNoteGroup.classList.toggle('d-none', !show);
    if (regRequestNote) {
      regRequestNote.required = show;
      if (!show) {
        regRequestNote.value = '';
      }
    }
  };

  if (regRequest) {
    regRequest.addEventListener('change', updateRequestNoteVisibility);
    updateRequestNoteVisibility();
  }

  // Bootstrap "needs-validation" helper (tetap kompatibel dengan verifikasi HTML5).
  const forms = document.querySelectorAll('form.needs-validation');

  const resolveSubmitAction = (form, submitter) => {
    if (submitter && submitter.name === 'action') {
      return String(submitter.value || '');
    }
    const fallback = form.querySelector('button[name="action"], input[type="submit"][name="action"]');
    return fallback ? String(fallback.value || '') : '';
  };

  const applyConditionalRequired = (form, submitter) => {
    const fields = form.querySelectorAll('[data-require-on]');
    if (!fields.length) return;
    const actionValue = resolveSubmitAction(form, submitter);
    if (actionValue === '') return;
    const normalizedAction = actionValue.toLowerCase();
    for (const field of fields) {
      const raw = field.getAttribute('data-require-on') || '';
      const requiredOn = raw
        .split(',')
        .map((value) => value.trim().toLowerCase())
        .filter(Boolean);
      field.required = requiredOn.includes(normalizedAction);
    }
  };

  for (const form of forms) {
    form.addEventListener(
      'submit',
      (event) => {
        validatePasswordMatch();
        applyConditionalRequired(form, event.submitter || document.activeElement);
        const isValid = form.checkValidity();
        if (!isValid) {
          event.preventDefault();
          event.stopPropagation();
        }
        form.classList.add('was-validated');
      },
      false
    );
    form.addEventListener('reset', () => {
      form.classList.remove('was-validated');
    });
  }

  // ===== Legacy SPA mode (jika masih ada markup lama) =====
  const registerForm = document.getElementById('registerForm');
  const loginForm = document.getElementById('loginForm');
  const captchaSection = document.getElementById('captchaSection');
  const statusMessage = document.getElementById('statusMessage');
  const stepBadge = document.getElementById('stepBadge');
  const formTitle = document.getElementById('formTitle');

  const backToRegister = document.getElementById('backToRegister');
  const backToLogin = document.getElementById('backToLogin');
  const refreshCaptcha = document.getElementById('refreshCaptcha');
  const verifyCaptcha = document.getElementById('verifyCaptcha');
  const clearCaptcha = document.getElementById('clearCaptcha');
  const goToLogin = document.getElementById('goToLogin');

  const loginEmail = document.getElementById('loginEmail');
  const loginPass = document.getElementById('loginPass');
  const regEmail = document.getElementById('regEmail');
  const regName = document.getElementById('regName');
  const regBirth = document.getElementById('regBirth');
  const regNik = document.getElementById('regNik');
  const regAddress = document.getElementById('regAddress');
  const captchaInput = document.getElementById('captchaInput');
  const captchaCode = document.getElementById('captchaCode');
  const regPhone = document.getElementById('regPhone');

  const spaReady =
    registerForm &&
    loginForm &&
    captchaSection &&
    statusMessage &&
    stepBadge &&
    formTitle &&
    backToRegister &&
    backToLogin &&
    refreshCaptcha &&
    verifyCaptcha &&
    clearCaptcha &&
    loginEmail &&
    loginPass &&
    regEmail &&
    regPass &&
    regPass2 &&
    regName &&
    regBirth &&
    regNik &&
    regAddress &&
    regPhone &&
    regRequest &&
    captchaInput &&
    captchaCode;

  if (!spaReady) return;

  const state = { user: null, captcha: '' };
  const API_URL = 'api.php';

  function showRegister() {
    formTitle.textContent = 'Pendaftaran Akun Pasien';
    stepBadge.textContent = 'Langkah 1/3';
    registerForm.classList.remove('d-none');
    loginForm.classList.add('d-none');
    captchaSection.classList.add('d-none');
    statusMessage.classList.add('d-none');
  }

  function showLogin() {
    formTitle.textContent = 'Login Pasien';
    stepBadge.textContent = 'Langkah 2/3';
    registerForm.classList.add('d-none');
    loginForm.classList.remove('d-none');
    captchaSection.classList.add('d-none');
    statusMessage.classList.add('d-none');
  }

  function showCaptcha() {
    formTitle.textContent = 'Verifikasi Captcha';
    stepBadge.textContent = 'Langkah 3/3';
    registerForm.classList.add('d-none');
    loginForm.classList.add('d-none');
    captchaSection.classList.remove('d-none');
    statusMessage.classList.add('d-none');
    captchaInput.value = '';
    generateCaptcha();
  }

  function generateCaptcha() {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    let code = '';
    for (let i = 0; i < 6; i += 1) {
      code += chars.charAt(Math.floor(Math.random() * chars.length));
    }
    state.captcha = code;
    captchaCode.textContent = code;
  }

  function showStatus(message, type = 'info') {
    statusMessage.className = `alert alert-${type} mt-3 mb-0`;
    statusMessage.textContent = message;
    statusMessage.classList.remove('d-none');
  }

  function bootstrapValidate(form) {
    if (!form.checkValidity()) {
      form.classList.add('was-validated');
      return false;
    }
    form.classList.remove('was-validated');
    return true;
  }

  registerForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    validatePasswordMatch();
    if (!bootstrapValidate(registerForm)) return;

    const payload = {
      name: regName.value.trim(),
      birth: regBirth.value.trim(),
      nik: regNik.value.trim(),
      address: regAddress.value.trim(),
      phone: regPhone.value.trim(),
      request: regRequest.value,
      requestLabel: regRequest.options[regRequest.selectedIndex]?.text || regRequest.value,
      request_note: regRequestNote ? regRequestNote.value.trim() : '',
      email: regEmail.value.trim().toLowerCase(),
      password: regPass.value
    };

    const res = await sendApi('register', payload);
    if (!res.success) {
      showStatus(res.message || 'Pendaftaran gagal.', 'danger');
      return;
    }

    state.user = res.user || { email: payload.email };
    loginEmail.value = state.user.email;
    showStatus('Pendaftaran berhasil. Silakan login.', 'success');
    showLogin();
  });

  loginForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!bootstrapValidate(loginForm)) return;

    const email = loginEmail.value.trim().toLowerCase();
    const pass = loginPass.value;

    const res = await sendApi('login', { email, password: pass });
    if (!res.success) {
      showStatus(res.message || 'Email atau kata sandi salah.', 'danger');
      return;
    }

    state.user = res.user || { email };
    showCaptcha();
  });

  backToRegister.addEventListener('click', showRegister);
  backToLogin.addEventListener('click', showLogin);
  goToLogin?.addEventListener('click', () => {
    showStatus('Silakan login dengan akun yang sudah ada.', 'info');
    showLogin();
  });

  refreshCaptcha.addEventListener('click', () => {
    generateCaptcha();
    showStatus('Captcha diperbarui.', 'info');
  });

  clearCaptcha.addEventListener('click', () => {
    captchaInput.value = '';
    captchaInput.focus();
    statusMessage.classList.add('d-none');
  });

  verifyCaptcha.addEventListener('click', () => {
    const input = captchaInput.value.trim().toUpperCase();
    if (!input) {
      showStatus('Isi captcha terlebih dahulu.', 'warning');
      return;
    }
    if (input === state.captcha) {
      showStatus(`Verifikasi berhasil. Selamat datang, ${state.user?.name || 'Pasien'}!`, 'success');
      setTimeout(() => {
        window.location.assign('surat.php');
      }, 400);
    } else {
      showStatus('Captcha salah. Silakan coba lagi.', 'danger');
    }
  });

  // Inisialisasi captcha awal
  generateCaptcha();

  async function sendApi(action, data) {
    try {
      const res = await fetch(`${API_URL}?action=${encodeURIComponent(action)}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(data ?? {})
      });
      const json = await res.json();
      return json;
    } catch (err) {
      console.error(err);
      return { success: false, message: 'Terjadi kesalahan koneksi ke server.' };
    }
  }
})();

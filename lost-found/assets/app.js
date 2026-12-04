(function () {
  'use strict';

  var csrf = document.querySelector('meta[name="csrf"]').content;
  var items = [];
  var filters = { type: 'All', category: 'All', search: '' };

  var grid = document.getElementById('grid');
  var emptyMsg = document.getElementById('empty');
  var messageBox = document.getElementById('message');
  var modal = document.getElementById('modal');
  var form = document.getElementById('reportForm');
  var formError = document.getElementById('formError');

  /* ---------- API helper ---------- */
  function api(method, body, query) {
    var opts = { method: method, headers: { 'X-CSRF-Token': csrf } };
    if (body instanceof FormData) {
      opts.body = body;                       // multipart (pictures) - browser sets the header
    } else if (body) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    return fetch('api.php' + (query || ''), opts).then(function (res) {
      if (res.status === 401) { window.location = 'login.php'; throw new Error('Not logged in'); }
      return res.json().then(function (data) {
        if (!res.ok) throw new Error(data.error || 'Request failed');
        return data;
      });
    });
  }

  function showMessage(text, type) {
    messageBox.textContent = text;
    messageBox.className = 'alert alert-' + (type || 'success');
    messageBox.hidden = false;
    clearTimeout(showMessage.t);
    showMessage.t = setTimeout(function () { messageBox.hidden = true; }, 3500);
  }

  function loadItems() {
    return api('GET').then(function (data) {
      items = data;
      render();
    }).catch(function (err) { showMessage(err.message, 'error'); });
  }

  /* ---------- Rendering (uses textContent => safe from XSS) ---------- */
  function el(tag, className, text) {
    var n = document.createElement(tag);
    if (className) n.className = className;
    if (text !== undefined) n.textContent = text;
    return n;
  }

  function render() {
    // Stats always reflect all items
    var claimed = items.filter(function (i) { return i.status === 'Claimed'; }).length;
    document.getElementById('statTotal').textContent = items.length;
    document.getElementById('statClaimed').textContent = claimed;
    document.getElementById('statActive').textContent = items.length - claimed;

    var q = filters.search.toLowerCase();
    var visible = items.filter(function (i) {
      return (filters.type === 'All' || i.report_type === filters.type) &&
             (filters.category === 'All' || i.category === filters.category) &&
             (!q || i.title.toLowerCase().indexOf(q) !== -1 || i.location.toLowerCase().indexOf(q) !== -1);
    });

    grid.innerHTML = '';
    visible.forEach(function (item) { grid.appendChild(buildCard(item)); });
    emptyMsg.hidden = visible.length > 0;
  }

  function buildCard(item) {
    var claimed = item.status === 'Claimed';
    var kind = claimed ? 'claimed' : item.report_type.toLowerCase();
    var card = el('article', 'card ' + kind);

    var top = el('div', 'card-top');
    top.appendChild(el('span', 'badge ' + kind, claimed ? 'CLAIMED' : item.report_type.toUpperCase()));
    top.appendChild(el('span', 'tag', item.category));
    card.appendChild(top);

    if (item.images && item.images.length) {
      var gallery = el('div', 'gallery');
      item.images.forEach(function (url) {
        var a = el('a', 'thumb');
        a.href = url; a.target = '_blank'; a.rel = 'noopener';
        var img = document.createElement('img');
        img.src = url; img.alt = item.title; img.loading = 'lazy';
        a.appendChild(img);
        gallery.appendChild(a);
      });
      card.appendChild(gallery);
    }

    card.appendChild(el('h3', '', item.title));
    card.appendChild(el('div', 'loc', '\uD83D\uDCCD ' + item.location));
    if (item.description) card.appendChild(el('p', 'desc', item.description));

    var meta = el('div', 'meta');
    meta.appendChild(el('div', '', '\uD83D\uDC64 ' + item.reporter_name));
    meta.appendChild(el('div', '', '\uD83D\uDCDE ' + item.contact_info));
    meta.appendChild(el('div', '', '\uD83D\uDD52 ' + new Date(item.created_at.replace(' ', 'T')).toLocaleString()));
    card.appendChild(meta);

    // Anyone except the poster can claim an active item
    if (!item.is_owner && !claimed) {
      var cl = el('div', 'card-actions');
      var isFound = item.report_type === 'Found';
      var label = isFound ? '\u2705 This is mine' : '\uD83D\uDE4B I found this';
      var claimBtn2 = el('button', 'btn btn-primary btn-sm', item.already_matched ? 'Matched \u2714' : label);
      if (item.already_matched || item.attempts_left <= 0) {
        claimBtn2.disabled = true;
        if (!item.already_matched) claimBtn2.textContent = 'No attempts left';
      } else {
        claimBtn2.addEventListener('click', function () { openClaim(item); });
      }
      cl.appendChild(claimBtn2);
      card.appendChild(cl);
    }

    if (item.is_owner && item.match_count > 0) {
      var mb = el('button', 'btn btn-match btn-sm', '\uD83C\uDF89 ' + item.match_count + ' match' + (item.match_count > 1 ? 'es' : '') + ' \u2013 view');
      mb.addEventListener('click', function () { openMatches(item); });
      card.appendChild(mb);
    }

    if (item.can_manage) {
      var actions = el('div', 'card-actions');
      if (!claimed) {
        var claimBtn = el('button', 'btn btn-success btn-sm', 'Mark as Claimed');
        claimBtn.addEventListener('click', function () { claimItem(item); });
        actions.appendChild(claimBtn);
      } else {
        actions.appendChild(el('span', 'muted', 'Resolved'));
      }
      var delBtn = el('button', 'del-btn', '\uD83D\uDDD1');
      delBtn.title = 'Delete report';
      delBtn.setAttribute('aria-label', 'Delete report');
      delBtn.addEventListener('click', function () { deleteItem(item); });
      actions.appendChild(delBtn);
      card.appendChild(actions);
    }
    return card;
  }

  /* ---------- Actions ---------- */
  function claimItem(item) {
    if (!confirm('Mark "' + item.title + '" as claimed?')) return;
    api('POST', { action: 'claim', id: item.id })
      .then(function () { showMessage('Item marked as claimed.'); return loadItems(); })
      .catch(function (err) { showMessage(err.message, 'error'); });
  }

  function deleteItem(item) {
    if (!confirm('Delete the report "' + item.title + '"? This cannot be undone.')) return;
    api('POST', { action: 'delete', id: item.id })
      .then(function () { showMessage('Report deleted.'); return loadItems(); })
      .catch(function (err) { showMessage(err.message, 'error'); });
  }

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    formError.hidden = true;
    var btn = form.querySelector('button[type=submit]');
    var fd = new FormData(form);
    fd.append('action', 'create');
    btn.disabled = true; btn.textContent = 'Submitting...';
    api('POST', fd).then(function () {
      closeModal();
      form.reset();
      form.reporter_name.value = form.dataset.name || form.reporter_name.value;
      showMessage('Report submitted. Everyone on the portal is being notified by email.');
      return loadItems();
    }).catch(function (err) {
      formError.textContent = err.message;
      formError.hidden = false;
    }).then(function () { btn.disabled = false; btn.textContent = 'Submit Report'; });
  });

  /* ---------- Claim flow ---------- */
  var claimModal = document.getElementById('claimModal');
  var claimForm = document.getElementById('claimForm');
  var claimError = document.getElementById('claimError');
  var claimResult = document.getElementById('claimResult');
  var claimItemObj = null;

  function openClaim(item) {
    claimItemObj = item;
    var isFound = item.report_type === 'Found';
    document.getElementById('claimTitle').textContent = (isFound ? 'Claim: ' : 'Found it? ') + item.title;
    document.getElementById('claimHelp').textContent = isFound
      ? 'Describe your item in your own words. If it matches what the finder knows, the finder is told right away.'
      : 'Describe the item you found. If it matches the owner\u2019s details, the owner is told right away.';
    document.getElementById('claimLabel').textContent = isFound ? 'Describe YOUR item' : 'Describe the item you found';
    claimForm.reset(); claimForm.hidden = false;
    claimError.hidden = true; claimResult.hidden = true; claimResult.innerHTML = '';
    claimModal.hidden = false;
    claimForm.elements['message'].focus();
  }
  function closeClaim() { claimModal.hidden = true; }

  claimForm.addEventListener('submit', function (ev) {
    ev.preventDefault();
    claimError.hidden = true;
    var btn = document.getElementById('claimSubmit');
    var fd = new FormData(claimForm);
    fd.append('action', 'submit_claim');
    fd.append('item_id', claimItemObj.id);
    btn.disabled = true; btn.textContent = 'Checking...';
    api('POST', fd).then(function (res) {
      if (!res.matched) {
        claimError.textContent = res.message;
        claimError.hidden = false;
        return loadItems();
      }
      claimForm.hidden = true;
      claimResult.innerHTML = '';
      claimResult.appendChild(el('div', 'alert alert-success', res.message));
      var box = el('div', 'meta contact-box');
      box.appendChild(el('div', '', '\uD83D\uDC64 ' + res.contact.name));
      box.appendChild(el('div', '', '\uD83D\uDCDE ' + res.contact.info));
      if (res.contact.email) box.appendChild(el('div', '', '\u2709 ' + res.contact.email));
      claimResult.appendChild(box);
      claimResult.hidden = false;
      return loadItems();
    }).catch(function (err) {
      claimError.textContent = err.message;
      claimError.hidden = false;
    }).then(function () { btn.disabled = false; btn.textContent = 'Submit claim'; });
  });
  document.getElementById('closeClaim').addEventListener('click', closeClaim);
  claimModal.addEventListener('click', function (e) { if (e.target === claimModal) closeClaim(); });

  /* ---------- Owner: matches ---------- */
  var matchModal = document.getElementById('matchModal');
  function openMatches(item) {
    var list = document.getElementById('matchList');
    document.getElementById('matchTitle').textContent = 'Matches: ' + item.title;
    list.innerHTML = '';
    list.appendChild(el('p', 'muted', 'Loading...'));
    matchModal.hidden = false;
    api('GET', null, '?action=claims&item_id=' + item.id).then(function (res) {
      list.innerHTML = '';
      if (!res.claims.length) { list.appendChild(el('p', 'muted', 'No matches yet.')); return; }
      res.claims.forEach(function (c) {
        var box = el('div', 'match-box');
        box.appendChild(el('div', 'match-name', '\uD83D\uDC64 ' + c.name));
        var mail = el('div', 'loc', '\u2709 ');
        var a = el('a', '', c.email); a.href = 'mailto:' + c.email;
        mail.appendChild(a); box.appendChild(mail);
        box.appendChild(el('p', 'desc', c.message));
        if (c.images.length) {
          var g = el('div', 'gallery');
          c.images.forEach(function (url) {
            var t = el('a', 'thumb'); t.href = url; t.target = '_blank'; t.rel = 'noopener';
            var im = document.createElement('img'); im.src = url; im.alt = 'Claim picture'; t.appendChild(im); g.appendChild(t);
          });
          box.appendChild(g);
        }
        box.appendChild(el('small', 'muted', new Date(c.created_at.replace(' ', 'T')).toLocaleString()));
        list.appendChild(box);
      });
    }).catch(function (err) { list.innerHTML = ''; list.appendChild(el('p', 'form-error', err.message)); });
  }
  document.getElementById('closeMatch').addEventListener('click', function () { matchModal.hidden = true; });
  matchModal.addEventListener('click', function (e) { if (e.target === matchModal) matchModal.hidden = true; });

  /* ---------- Modal ---------- */
  function openModal() { modal.hidden = false; form.elements['title'].focus(); }
  function closeModal() { modal.hidden = true; formError.hidden = true; }
  form.dataset.name = form.reporter_name.value;
  document.getElementById('openModal').addEventListener('click', openModal);
  document.getElementById('closeModal').addEventListener('click', closeModal);
  modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
  document.addEventListener('keydown', function (e) { if (e.key !== 'Escape') return; if (!modal.hidden) closeModal(); if (!claimModal.hidden) closeClaim(); if (!matchModal.hidden) matchModal.hidden = true; });

  /* ---------- Filters ---------- */
  function bindGroup(containerId, selector, attr, key) {
    document.getElementById(containerId).addEventListener('click', function (e) {
      var btn = e.target.closest(selector);
      if (!btn) return;
      this.querySelectorAll(selector).forEach(function (b) { b.classList.remove('active'); });
      btn.classList.add('active');
      filters[key] = btn.getAttribute(attr);
      render();
    });
  }
  bindGroup('typeTabs', '.tab', 'data-type', 'type');
  bindGroup('categoryPills', '.pill', 'data-cat', 'category');
  document.getElementById('searchInput').addEventListener('input', function (e) {
    filters.search = e.target.value.trim();
    render();
  });

  loadItems();
})();

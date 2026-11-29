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
  function api(method, body) {
    var opts = { method: method, headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf } };
    if (body) opts.body = JSON.stringify(body);
    return fetch('api.php', opts).then(function (res) {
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

    card.appendChild(el('h3', '', item.title));
    card.appendChild(el('div', 'loc', '\uD83D\uDCCD ' + item.location));
    if (item.description) card.appendChild(el('p', 'desc', item.description));

    var meta = el('div', 'meta');
    meta.appendChild(el('div', '', '\uD83D\uDC64 ' + item.reporter_name));
    meta.appendChild(el('div', '', '\uD83D\uDCDE ' + item.contact_info));
    meta.appendChild(el('div', '', '\uD83D\uDD52 ' + new Date(item.created_at.replace(' ', 'T')).toLocaleString()));
    card.appendChild(meta);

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
    var data = { action: 'create' };
    new FormData(form).forEach(function (v, k) { data[k] = v; });
    api('POST', data).then(function () {
      closeModal();
      form.reset();
      form.reporter_name.value = form.dataset.name || form.reporter_name.value;
      showMessage('Report submitted successfully.');
      return loadItems();
    }).catch(function (err) {
      formError.textContent = err.message;
      formError.hidden = false;
    });
  });

  /* ---------- Modal ---------- */
  function openModal() { modal.hidden = false; form.elements['title'].focus(); }
  function closeModal() { modal.hidden = true; formError.hidden = true; }
  form.dataset.name = form.reporter_name.value;
  document.getElementById('openModal').addEventListener('click', openModal);
  document.getElementById('closeModal').addEventListener('click', closeModal);
  modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) closeModal(); });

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

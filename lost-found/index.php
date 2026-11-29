<?php
require __DIR__ . '/bootstrap.php';
$user = require_login();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf" content="<?= e(csrf_token()) ?>">
    <title>Campus Lost &amp; Found Portal</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="topbar">
    <div class="topbar-inner">
        <h1>&#128269; Campus Lost &amp; Found Portal</h1>
        <div class="userbox">
            <span>Hi, <b><?= e($user['name']) ?></b></span>
            <a class="btn btn-light btn-sm" href="logout.php">Log out</a>
        </div>
    </div>
</header>

<main class="container">
    <section class="stats">
        <div class="stat"><span id="statTotal">0</span><small>Total Reports</small></div>
        <div class="stat"><span id="statActive">0</span><small>Active Items</small></div>
        <div class="stat"><span id="statClaimed">0</span><small>Resolved / Claimed</small></div>
        <button class="btn btn-primary btn-lg" id="openModal">+ Report Lost / Found Item</button>
    </section>

    <section class="filters">
        <div class="tabs" id="typeTabs">
            <button class="tab active" data-type="All">All</button>
            <button class="tab" data-type="Lost">Lost</button>
            <button class="tab" data-type="Found">Found</button>
        </div>
        <input type="search" id="searchInput" placeholder="Search by title or location...">
        <div class="pills" id="categoryPills">
            <button class="pill active" data-cat="All">All</button>
            <button class="pill" data-cat="ID Cards">ID Cards</button>
            <button class="pill" data-cat="Electronics">Electronics</button>
            <button class="pill" data-cat="Books">Books</button>
            <button class="pill" data-cat="Keys">Keys</button>
            <button class="pill" data-cat="Others">Others</button>
        </div>
    </section>

    <div id="message" class="alert" hidden></div>
    <section class="grid" id="grid"></section>
    <p class="empty" id="empty" hidden>No items match your filters.</p>
</main>

<div class="modal-backdrop" id="modal" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
        <div class="modal-head">
            <h2 id="modalTitle">Report an Item</h2>
            <button class="icon-btn" id="closeModal" aria-label="Close">&times;</button>
        </div>
        <form id="reportForm" class="form-stack">
            <div class="row">
                <label>Type
                    <select name="report_type" required>
                        <option value="Lost">Lost</option>
                        <option value="Found">Found</option>
                    </select>
                </label>
                <label>Category
                    <select name="category" required>
                        <?php foreach (CATEGORIES as $c): ?><option><?= e($c) ?></option><?php endforeach; ?>
                    </select>
                </label>
            </div>
            <label>Item Title<input type="text" name="title" required maxlength="150" placeholder="e.g. Black wallet"></label>
            <label>Campus Location<input type="text" name="location" required maxlength="150" placeholder="e.g. Central Library"></label>
            <label>Description<textarea name="description" rows="3" maxlength="2000" placeholder="Colour, brand, marks..."></textarea></label>
            <div class="row">
                <label>Your Name<input type="text" name="reporter_name" required maxlength="100" value="<?= e($user['name']) ?>"></label>
                <label>Phone / Student ID<input type="text" name="contact_info" required maxlength="100"></label>
            </div>
            <div class="form-error" id="formError" hidden></div>
            <button class="btn btn-primary" type="submit">Submit Report</button>
        </form>
    </div>
</div>

<script src="assets/app.js"></script>
</body>
</html>

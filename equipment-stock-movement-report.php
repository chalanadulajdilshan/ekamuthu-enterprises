<!doctype html>
<?php
include 'class/include.php';
include 'auth.php';
$CATEGORY = new EquipmentCategory(null);
$categories = $CATEGORY->getActiveCategories();
?>

<head>
    <meta charset="utf-8" />
    <title>Stock Movement Report | <?php echo $COMPANY_PROFILE_DETAILS->name ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'main-css.php' ?>
    <style>
        .sm-card { cursor: pointer; transition: box-shadow .15s; }
        .sm-card:hover { box-shadow: 0 2px 10px rgba(0, 0, 0, .12); }
        .sm-card.active { outline: 2px solid currentColor; }
        #smTable td { vertical-align: middle; }
        #smTable .sub { font-size: 11px; color: #74788d; }
        @media print {
            .no-print, .page-title-box .btn, .dataTables_filter, .dataTables_length, .dataTables_paginate { display: none !important; }
        }
    </style>
</head>

<body data-layout="horizontal" data-topbar="colored">

    <div id="layout-wrapper">
        <?php include 'navigation.php' ?>

        <div class="main-content">
            <div class="page-content">
                <div class="container-fluid">

                    <div class="row">
                        <div class="col-12">
                            <div class="page-title-box d-flex align-items-center justify-content-between">
                                <div>
                                    <h4 class="mb-0">Stock Movement Report</h4>
                                    <small class="text-muted">උපකරණ තොග චලන වාර්තාව · <span id="sm-period">-</span></small>
                                </div>
                                <button type="button" class="btn btn-primary no-print" onclick="window.print()"><i class="uil uil-print me-1"></i> Print</button>
                            </div>
                        </div>
                    </div>

                    <!-- Filters -->
                    <div class="card no-print">
                        <div class="card-body">
                            <div class="row g-2 align-items-end">
                                <div class="col-md-1 col-6">
                                    <label class="form-label">Days</label>
                                    <input type="number" min="1" max="3650" class="form-control" id="days" value="30" placeholder="30">
                                </div>
                                <div class="col-md-2 col-6">
                                    <label class="form-label">From</label>
                                    <input type="date" class="form-control" id="from_date">
                                </div>
                                <div class="col-md-2 col-6">
                                    <label class="form-label">To</label>
                                    <input type="date" class="form-control" id="to_date">
                                </div>
                                <div class="col-md-2 col-6">
                                    <label class="form-label">Category</label>
                                    <select class="form-select" id="category_id">
                                        <option value="">All categories</option>
                                        <?php foreach ($categories as $c): ?>
                                            <option value="<?php echo (int) $c['id']; ?>"><?php echo htmlspecialchars($c['name']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2 col-6">
                                    <label class="form-label">Show</label>
                                    <select class="form-select" id="show">
                                        <option value="all">All items</option>
                                        <option value="moved">Moved (in or out)</option>
                                        <option value="out">Went OUT in period</option>
                                        <option value="in">Came IN in period</option>
                                        <option value="now_out">Currently out (with customers)</option>
                                        <option value="idle">No movement (idle)</option>
                                    </select>
                                </div>
                                <div class="col-md-3 col-12 d-flex gap-1 flex-wrap">
                                    <button type="button" id="btn-filter" class="btn btn-primary"><i class="uil uil-filter me-1"></i> Filter</button>
                                    <button type="button" class="btn btn-outline-secondary btn-days" data-days="7">7d</button>
                                    <button type="button" class="btn btn-outline-secondary btn-days" data-days="30">30d</button>
                                    <button type="button" class="btn btn-outline-secondary btn-days" data-days="90">90d</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Summary -->
                    <div class="row">
                        <div class="col-md col-6">
                            <div class="card border-danger border-start border-3 sm-card text-danger" data-show="out">
                                <div class="card-body py-3">
                                    <h6 class="mb-1">OUT (rented) in period</h6>
                                    <h4 class="mb-0" id="t-out">0</h4>
                                </div>
                            </div>
                        </div>
                        <div class="col-md col-6">
                            <div class="card border-success border-start border-3 sm-card text-success" data-show="in">
                                <div class="card-body py-3">
                                    <h6 class="mb-1">IN (returned) in period</h6>
                                    <h4 class="mb-0" id="t-in">0</h4>
                                </div>
                            </div>
                        </div>
                        <div class="col-md col-6">
                            <div class="card border-primary border-start border-3 sm-card text-primary" data-show="now_out">
                                <div class="card-body py-3">
                                    <h6 class="mb-1">Currently out</h6>
                                    <h4 class="mb-0" id="t-now-out">0</h4>
                                </div>
                            </div>
                        </div>
                        <div class="col-md col-6">
                            <div class="card border-info border-start border-3 sm-card text-info" data-show="all">
                                <div class="card-body py-3">
                                    <h6 class="mb-1">In yard now</h6>
                                    <h4 class="mb-0" id="t-in-yard">0</h4>
                                </div>
                            </div>
                        </div>
                        <div class="col-md col-6">
                            <div class="card border-warning border-start border-3 sm-card text-warning" data-show="idle">
                                <div class="card-body py-3">
                                    <h6 class="mb-1">Items with no movement</h6>
                                    <h4 class="mb-0" id="t-idle">0</h4>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Table -->
                    <div class="card">
                        <div class="card-body">
                            <div class="table-responsive">
                                <table class="table table-bordered table-striped table-hover nowrap w-100" id="smTable">
                                    <thead class="table-light">
                                        <tr>
                                            <th>#</th>
                                            <th>Code</th>
                                            <th>Equipment</th>
                                            <th>Category</th>
                                            <th class="text-end">Total</th>
                                            <th class="text-end">OUT</th>
                                            <th class="text-end">IN</th>
                                            <th class="text-end">Now Out</th>
                                            <th class="text-end">In Yard</th>
                                            <th>Status</th>
                                            <th class="text-end">Days Out (max / avg)</th>
                                            <th>Last Movement</th>
                                            <th class="text-end">Idle Days</th>
                                            <th class="no-print"></th>
                                        </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                            <p class="text-muted small mb-0 mt-2 no-print">
                                OUT = qty rented out in the period · IN = qty returned in the period · Now Out = still with customers today ·
                                Days Out = days since the oldest / average rent date of what is still out · Idle Days = days from the last OUT/IN to the end of the period.
                            </p>
                        </div>
                    </div>

                </div>
            </div>

            <!-- Details modal -->
            <div class="modal fade" id="smDetailsModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-xl modal-dialog-scrollable">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="smDetailsTitle">Movement Details</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Bill No</th>
                                            <th>Customer</th>
                                            <th>Sub Code</th>
                                            <th>Rent Date</th>
                                            <th class="text-end">Qty</th>
                                            <th class="text-end">Returned</th>
                                            <th class="text-end">Pending</th>
                                            <th>Last Return</th>
                                            <th class="text-end">Days Out</th>
                                            <th>State</th>
                                        </tr>
                                    </thead>
                                    <tbody id="smDetailsBody"></tbody>
                                </table>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        </div>
                    </div>
                </div>
            </div>

            <?php include 'footer.php' ?>
        </div>
    </div>

    <script src="assets/libs/jquery/jquery.min.js"></script>
    <script src="assets/libs/bootstrap/js/bootstrap.bundle.min.js"></script>
    <?php include 'main-js.php' ?>
    <script src="ajax/js/equipment-stock-movement-report.js?v=<?php echo time(); ?>"></script>
</body>

</html>

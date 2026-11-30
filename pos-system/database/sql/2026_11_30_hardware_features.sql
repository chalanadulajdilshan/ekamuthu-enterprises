-- =====================================================================
-- Ekamuthu POS - hardware features update (units, split payment, PO / GRN,
-- purchase returns, damaged stock, cash drawer, bank, expenses, cost = sell - 40%)
--
-- Same changes as migrations 2026_11_27_000100 and 2026_11_30_000100.
-- 1. BACK UP the POS database first (phpMyAdmin > Export).
-- 2. Select the POS database (e.g. chalcepi_pos) and run this file once.
-- 3. The last statements record the migrations, so the deploy hook's
--    `php artisan migrate` will not try to run them again.
-- Table names assume DB_PREFIX is empty (as in .env).
-- =====================================================================

SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- PART A: Sales returns tables.
-- SKIP PART A if the database already has the `sale_returns` table
-- (check:  SHOW TABLES LIKE 'sale_returns';)
-- ---------------------------------------------------------------------
create table `sale_returns` (`id` bigint unsigned not null auto_increment primary key, `return_no` varchar(30) not null, `sale_id` bigint unsigned not null, `branch_id` bigint unsigned not null, `user_id` bigint unsigned not null, `customer_id` bigint unsigned null, `item_count` int unsigned not null default '0', `subtotal` decimal(14, 2) not null comment 'Sum of qty x unit price, before bill discount / tax', `total` decimal(14, 2) not null comment 'Refund amount (bill discount and tax applied pro rata)', `cost_total` decimal(14, 2) not null default '0', `refund_method` varchar(10) not null default 'cash' comment 'cash|credit', `reason` varchar(200) null, `return_date` date not null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `sale_returns` add constraint `sale_returns_sale_id_foreign` foreign key (`sale_id`) references `sales` (`id`);
alter table `sale_returns` add constraint `sale_returns_branch_id_foreign` foreign key (`branch_id`) references `branches` (`id`);
alter table `sale_returns` add constraint `sale_returns_user_id_foreign` foreign key (`user_id`) references `users` (`id`);
alter table `sale_returns` add constraint `sale_returns_customer_id_foreign` foreign key (`customer_id`) references `customers` (`id`) on delete set null;
alter table `sale_returns` add index `sale_returns_branch_id_return_date_index`(`branch_id`, `return_date`);
alter table `sale_returns` add index `sale_returns_sale_id_index`(`sale_id`);
alter table `sale_returns` add unique `sale_returns_return_no_unique`(`return_no`);
create table `sale_return_items` (`id` bigint unsigned not null auto_increment primary key, `sale_return_id` bigint unsigned not null, `sale_item_id` bigint unsigned not null, `product_id` bigint unsigned not null, `name` varchar(150) not null, `qty` decimal(12, 3) not null, `unit_price` decimal(12, 2) not null, `cost_price` decimal(12, 2) not null default '0', `line_total` decimal(14, 2) not null comment 'qty x unit price') default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `sale_return_items` add constraint `sale_return_items_sale_return_id_foreign` foreign key (`sale_return_id`) references `sale_returns` (`id`) on delete cascade;
alter table `sale_return_items` add constraint `sale_return_items_sale_item_id_foreign` foreign key (`sale_item_id`) references `sale_items` (`id`);
alter table `sale_return_items` add constraint `sale_return_items_product_id_foreign` foreign key (`product_id`) references `products` (`id`);
alter table `sale_return_items` add index `sale_return_items_sale_item_id_index`(`sale_item_id`);
alter table `sale_return_items` add index `sale_return_items_product_id_sale_return_id_index`(`product_id`, `sale_return_id`);
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_11_27_000100_create_sale_returns_tables', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_11_27_000100_create_sale_returns_tables');

-- ---------------------------------------------------------------------
-- PART B: Hardware features
-- ---------------------------------------------------------------------
create table `product_units` (`id` bigint unsigned not null auto_increment primary key, `product_id` bigint unsigned not null, `name` varchar(15) not null, `factor` decimal(14, 4) not null comment 'Base units in ONE of this unit', `sell_price` decimal(12, 2) null comment 'NULL = base price x factor', `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `product_units` add constraint `product_units_product_id_foreign` foreign key (`product_id`) references `products` (`id`) on delete cascade;
alter table `product_units` add unique `product_units_product_id_name_unique`(`product_id`, `name`);
alter table `sale_items` add `unit` varchar(15) null after `product_id`;
alter table `sale_items` add `unit_factor` decimal(14, 4) not null default '1' comment 'Base qty per 1 of unit' after `unit`;
alter table `sale_return_items` add `unit` varchar(15) null after `product_id`;
alter table `sale_return_items` add `unit_factor` decimal(14, 4) not null default '1' comment 'Base qty per 1 of unit' after `unit`;
alter table `purchase_items` add `unit` varchar(15) null after `product_id`;
alter table `purchase_items` add `unit_factor` decimal(14, 4) not null default '1' comment 'Base qty per 1 of unit' after `unit`;
alter table `sales` add `cash_amount` decimal(14, 2) not null default '0' comment 'Cash kept (after change)' after `change_amount`;
alter table `sales` add `card_amount` decimal(14, 2) not null default '0' after `cash_amount`;
alter table `sales` add `bank_amount` decimal(14, 2) not null default '0' after `card_amount`;
UPDATE sales SET cash_amount = CASE payment_method WHEN 'cash' THEN total WHEN 'credit' THEN paid_amount ELSE 0 END, card_amount = CASE payment_method WHEN 'card' THEN total ELSE 0 END, bank_amount = CASE payment_method WHEN 'bank' THEN total ELSE 0 END;
create table `bank_accounts` (`id` bigint unsigned not null auto_increment primary key, `name` varchar(80) not null, `bank_name` varchar(80) null, `account_no` varchar(40) null, `opening_balance` decimal(14, 2) not null default '0', `opening_date` date null, `is_default` tinyint(1) not null default '0' comment 'Card / bank sales are banked here', `is_active` tinyint(1) not null default '1', `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
create table `bank_transactions` (`id` bigint unsigned not null auto_increment primary key, `bank_account_id` bigint unsigned not null, `branch_id` bigint unsigned not null, `user_id` bigint unsigned not null, `txn_date` date not null, `direction` varchar(3) not null comment 'in|out', `type` varchar(20) not null comment 'charge|interest|transfer|cheque|other', `amount` decimal(14, 2) not null, `ref_no` varchar(60) null, `note` varchar(200) null, `created_at` timestamp not null default CURRENT_TIMESTAMP) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `bank_transactions` add constraint `bank_transactions_bank_account_id_foreign` foreign key (`bank_account_id`) references `bank_accounts` (`id`);
alter table `bank_transactions` add constraint `bank_transactions_branch_id_foreign` foreign key (`branch_id`) references `branches` (`id`);
alter table `bank_transactions` add constraint `bank_transactions_user_id_foreign` foreign key (`user_id`) references `users` (`id`);
alter table `bank_transactions` add index `bank_transactions_bank_account_id_txn_date_index`(`bank_account_id`, `txn_date`);
alter table `cash_entries` add `method` varchar(10) not null default 'cash' comment 'cash|bank|card - only cash is in the cash book' after `amount`;
alter table `cash_entries` add `category` varchar(60) null comment 'Expense category' after `type`;
alter table `cash_entries` add `bank_account_id` bigint unsigned null after `method`;
alter table `cash_entries` add constraint `cash_entries_bank_account_id_foreign` foreign key (`bank_account_id`) references `bank_accounts` (`id`) on delete set null;
alter table `cash_entries` add index `cash_entries_branch_id_type_entry_date_index`(`branch_id`, `type`, `entry_date`);
create table `expense_categories` (`id` bigint unsigned not null auto_increment primary key, `name` varchar(60) not null, `is_active` tinyint(1) not null default '1', `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `expense_categories` add unique `expense_categories_name_unique`(`name`);
insert into `expense_categories` (`created_at`, `name`, `updated_at`) values (NOW(), 'Electricity', NOW()), (NOW(), 'Water', NOW()), (NOW(), 'Rent', NOW()), (NOW(), 'Salaries & wages', NOW()), (NOW(), 'Transport', NOW()), (NOW(), 'Telephone & internet', NOW()), (NOW(), 'Repairs & maintenance', NOW()), (NOW(), 'Stationery', NOW()), (NOW(), 'Tea & refreshments', NOW()), (NOW(), 'Bank charges', NOW()), (NOW(), 'Other', NOW());
create table `cash_drawers` (`id` bigint unsigned not null auto_increment primary key, `branch_id` bigint unsigned not null, `user_id` bigint unsigned not null, `status` varchar(8) not null default 'open' comment 'open|closed', `opened_at` timestamp not null default CURRENT_TIMESTAMP, `opening_float` decimal(14, 2) not null default '0', `closed_at` timestamp null, `expected` decimal(14, 2) null, `counted` decimal(14, 2) null, `difference` decimal(14, 2) null comment 'counted - expected', `summary` json null comment 'Breakdown at closing', `note` varchar(200) null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `cash_drawers` add constraint `cash_drawers_branch_id_foreign` foreign key (`branch_id`) references `branches` (`id`);
alter table `cash_drawers` add constraint `cash_drawers_user_id_foreign` foreign key (`user_id`) references `users` (`id`);
alter table `cash_drawers` add index `cash_drawers_branch_id_user_id_status_index`(`branch_id`, `user_id`, `status`);
alter table `cash_drawers` add index `cash_drawers_branch_id_opened_at_index`(`branch_id`, `opened_at`);
create table `purchase_orders` (`id` bigint unsigned not null auto_increment primary key, `po_no` varchar(30) not null, `supplier_id` bigint unsigned not null, `branch_id` bigint unsigned not null, `user_id` bigint unsigned not null, `po_date` date not null, `expected_date` date null, `status` varchar(10) not null default 'open' comment 'open|partial|received|cancelled', `total` decimal(14, 2) not null default '0', `note` varchar(255) null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `purchase_orders` add constraint `purchase_orders_supplier_id_foreign` foreign key (`supplier_id`) references `suppliers` (`id`);
alter table `purchase_orders` add constraint `purchase_orders_branch_id_foreign` foreign key (`branch_id`) references `branches` (`id`);
alter table `purchase_orders` add constraint `purchase_orders_user_id_foreign` foreign key (`user_id`) references `users` (`id`);
alter table `purchase_orders` add index `purchase_orders_branch_id_status_id_index`(`branch_id`, `status`, `id`);
alter table `purchase_orders` add index `purchase_orders_supplier_id_id_index`(`supplier_id`, `id`);
alter table `purchase_orders` add unique `purchase_orders_po_no_unique`(`po_no`);
create table `purchase_order_items` (`id` bigint unsigned not null auto_increment primary key, `purchase_order_id` bigint unsigned not null, `product_id` bigint unsigned not null, `unit` varchar(15) null, `unit_factor` decimal(14, 4) not null default '1', `qty` decimal(12, 3) not null comment 'Ordered, in unit', `received_qty` decimal(12, 3) not null default '0' comment 'Received so far, in unit', `unit_cost` decimal(12, 2) not null comment 'Per unit', `line_total` decimal(14, 2) not null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `purchase_order_items` add constraint `purchase_order_items_purchase_order_id_foreign` foreign key (`purchase_order_id`) references `purchase_orders` (`id`) on delete cascade;
alter table `purchase_order_items` add constraint `purchase_order_items_product_id_foreign` foreign key (`product_id`) references `products` (`id`);
alter table `purchases` add `purchase_order_id` bigint unsigned null after `user_id`;
alter table `purchases` add constraint `purchases_purchase_order_id_foreign` foreign key (`purchase_order_id`) references `purchase_orders` (`id`) on delete set null;
alter table `purchases` add `due_date` date null after `invoice_no`;
alter table `purchases` add `payment_method` varchar(10) not null default 'cash' comment 'How "paid" was paid at the GRN' after `paid`;
alter table `purchases` add `bank_account_id` bigint unsigned null after `payment_method`;
alter table `purchases` add constraint `purchases_bank_account_id_foreign` foreign key (`bank_account_id`) references `bank_accounts` (`id`) on delete set null;
alter table `purchases` add `settled` decimal(14, 2) not null default '0' comment 'paid + later payments / return credits allocated' after `bank_account_id`;
UPDATE purchases SET settled = paid;
alter table `purchase_items` add `purchase_order_item_id` bigint unsigned null after `purchase_id`;
create table `purchase_returns` (`id` bigint unsigned not null auto_increment primary key, `return_no` varchar(30) not null, `supplier_id` bigint unsigned not null, `purchase_id` bigint unsigned null, `branch_id` bigint unsigned not null, `user_id` bigint unsigned not null, `return_date` date not null, `total` decimal(14, 2) not null, `refund_method` varchar(10) not null default 'credit' comment 'credit (less we owe) | cash', `reason` varchar(200) null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `purchase_returns` add constraint `purchase_returns_supplier_id_foreign` foreign key (`supplier_id`) references `suppliers` (`id`);
alter table `purchase_returns` add constraint `purchase_returns_purchase_id_foreign` foreign key (`purchase_id`) references `purchases` (`id`) on delete set null;
alter table `purchase_returns` add constraint `purchase_returns_branch_id_foreign` foreign key (`branch_id`) references `branches` (`id`);
alter table `purchase_returns` add constraint `purchase_returns_user_id_foreign` foreign key (`user_id`) references `users` (`id`);
alter table `purchase_returns` add index `purchase_returns_branch_id_return_date_index`(`branch_id`, `return_date`);
alter table `purchase_returns` add index `purchase_returns_supplier_id_id_index`(`supplier_id`, `id`);
alter table `purchase_returns` add unique `purchase_returns_return_no_unique`(`return_no`);
create table `purchase_return_items` (`id` bigint unsigned not null auto_increment primary key, `purchase_return_id` bigint unsigned not null, `product_id` bigint unsigned not null, `unit` varchar(15) null, `unit_factor` decimal(14, 4) not null default '1', `qty` decimal(12, 3) not null, `unit_cost` decimal(12, 2) not null, `line_total` decimal(14, 2) not null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `purchase_return_items` add constraint `purchase_return_items_purchase_return_id_foreign` foreign key (`purchase_return_id`) references `purchase_returns` (`id`) on delete cascade;
alter table `purchase_return_items` add constraint `purchase_return_items_product_id_foreign` foreign key (`product_id`) references `products` (`id`);
alter table `purchase_return_items` add index `purchase_return_items_product_id_index`(`product_id`);
alter table `supplier_payments` add `purchase_id` bigint unsigned null after `supplier_id`;
alter table `supplier_payments` add constraint `supplier_payments_purchase_id_foreign` foreign key (`purchase_id`) references `purchases` (`id`) on delete set null;
alter table `supplier_payments` add `ref_no` varchar(60) null comment 'Cheque / slip / card ref' after `method`;
alter table `supplier_payments` add `bank_account_id` bigint unsigned null after `ref_no`;
alter table `supplier_payments` add constraint `supplier_payments_bank_account_id_foreign` foreign key (`bank_account_id`) references `bank_accounts` (`id`) on delete set null;
alter table `supplier_payments` add index `supplier_payments_branch_id_created_at_index`(`branch_id`, `created_at`);
alter table `customer_payments` add `ref_no` varchar(60) null comment 'Cheque / slip / card ref' after `method`;
alter table `customer_payments` add `bank_account_id` bigint unsigned null after `ref_no`;
alter table `customer_payments` add constraint `customer_payments_bank_account_id_foreign` foreign key (`bank_account_id`) references `bank_accounts` (`id`) on delete set null;
alter table `customer_payments` add index `customer_payments_branch_id_created_at_index`(`branch_id`, `created_at`);
create table `damages` (`id` bigint unsigned not null auto_increment primary key, `ref_no` varchar(30) not null, `branch_id` bigint unsigned not null, `product_id` bigint unsigned not null, `user_id` bigint unsigned not null, `damage_date` date not null, `qty` decimal(12, 3) not null comment 'Base unit', `unit_cost` decimal(12, 2) not null, `total_cost` decimal(14, 2) not null, `reason` varchar(30) not null comment 'broken|expired|rusted|water|missing|other', `note` varchar(200) null, `created_at` timestamp not null default CURRENT_TIMESTAMP) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `damages` add constraint `damages_branch_id_foreign` foreign key (`branch_id`) references `branches` (`id`);
alter table `damages` add constraint `damages_product_id_foreign` foreign key (`product_id`) references `products` (`id`);
alter table `damages` add constraint `damages_user_id_foreign` foreign key (`user_id`) references `users` (`id`);
alter table `damages` add index `damages_branch_id_damage_date_index`(`branch_id`, `damage_date`);
alter table `damages` add unique `damages_ref_no_unique`(`ref_no`);
-- Existing supplier payments settle each supplier's oldest invoices first
-- (purchases.settled = paid at GRN + share of later payments).
DROP TEMPORARY TABLE IF EXISTS `tmp_settle`;
CREATE TEMPORARY TABLE `tmp_settle` AS
SELECT p.`id`,
       LEAST(p.`total` - p.`paid`, GREATEST(0,
           COALESCE((SELECT SUM(sp.`amount`) FROM `supplier_payments` sp WHERE sp.`supplier_id` = p.`supplier_id`), 0)
         - COALESCE((SELECT SUM(x.`total` - x.`paid`) FROM `purchases` x
                     WHERE x.`supplier_id` = p.`supplier_id` AND x.`paid` < x.`total`
                       AND (x.`purchase_date` < p.`purchase_date` OR (x.`purchase_date` = p.`purchase_date` AND x.`id` < p.`id`))), 0)
       )) AS `extra`
FROM `purchases` p
WHERE p.`paid` < p.`total`;
UPDATE `purchases` p JOIN `tmp_settle` t ON t.`id` = p.`id` SET p.`settled` = ROUND(p.`paid` + t.`extra`, 2) WHERE t.`extra` > 0;
DROP TEMPORARY TABLE `tmp_settle`;

insert into `settings` (`key`, `value`) values ('cost_from_sell_pct', '40');
UPDATE products SET cost_price = ROUND(sell_price * 0.6, 2), price_mode = 'percent', markup_value = CASE WHEN sell_price > 0 THEN ROUND((sell_price - ROUND(sell_price * 0.6, 2)) / ROUND(sell_price * 0.6, 2) * 100, 2) ELSE 0 END;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_11_30_000100_add_hardware_features', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_11_30_000100_add_hardware_features');

-- Laravel caches settings: after running this, open Settings in the POS and press Save once
-- (or run: php artisan cache:clear) so "cost = selling price - 40%" is picked up.

<?php

use kintai\Contract\View\Components\Button;
use kintai\Contract\View\Components\Flash;
use kintai\Contract\View\Components\Form;

/** @var string $title */
/** @var array<int, array<string, mixed>> $stores stores this user may see, with their total */
/** @var array<int, array<string, mixed>> $manage_stores stores where they may add money */
/** @var list<array<string, mixed>> $contributions */

$money = static fn(float $amount, array $store): string => format_currency($amount, (string) ($store['currency'] ?? 'EUR'), store_currency_style($store));
?>
<?php if ($css = bundle_asset('coffee-fund', 'css/coffee-fund.css')): ?>
<link rel="stylesheet" href="<?= $css ?>">
<?php endif; ?>

<div class="page-header">
    <h2 class="page-header__title"><?= htmlspecialchars($title) ?></h2>
</div>

<?= Flash::fromQuery('success', ['added' => __('coffee_fund_added'), 'deleted' => __('coffee_fund_deleted')])->render() ?>
<?= Flash::fromQuery('error', ['invalid' => __('coffee_fund_invalid')])->render() ?>

<ul class="coffee-fund-totals">
    <?php foreach ($stores as $store): ?>
        <li class="card coffee-fund-total">
            <span><?= htmlspecialchars((string) $store['name']) ?></span>
            <strong><?= htmlspecialchars($money((float) $store['total'], $store)) ?></strong>
        </li>
    <?php endforeach; ?>
</ul>

<?php if ($manage_stores !== []): ?>
    <form method="POST" action="<?= route_url('coffee_fund.store') ?>" class="card form-stack">
        <?= csrf_field() ?>
        <?= Form::select('store_id', __('coffee_fund_store'), array_map(fn(array $s): string => (string) $s['name'], $manage_stores)) ?>
        <?= Form::number('amount', __('coffee_fund_amount'), '', ['min' => '0.01', 'step' => '0.01', 'required' => 'required']) ?>
        <?= Form::text('note', __('coffee_fund_note')) ?>
        <?= Button::make(__('coffee_fund_add'))->primary()->submit()->render() ?>
    </form>
<?php endif; ?>

<?php if ($contributions === []): ?>
    <div class="empty-state"><?= __('coffee_fund_empty') ?></div>
<?php else: ?>
    <ul class="coffee-fund-list">
        <?php foreach ($contributions as $row): ?>
            <li class="card coffee-fund-row">
                <strong><?= htmlspecialchars($money((float) $row['amount'], $row['store'])) ?></strong>
                <span><?= htmlspecialchars($row['contributor'] . ' · ' . $row['store']['name']) ?></span>
                <span><?= htmlspecialchars((string) ($row['note'] ?? '')) ?></span>
                <?php if ($row['can_delete']): ?>
                    <form method="POST" action="<?= route_url('coffee_fund.delete', ['id' => (int) $row['id']]) ?>" data-confirm="<?= htmlspecialchars(__('coffee_fund_delete_confirm')) ?>">
                        <?= csrf_field() ?>
                        <?= Button::make(__('coffee_fund_delete'))->danger()->sm()->submit()->render() ?>
                    </form>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

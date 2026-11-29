<?php

/**
 * 世界杯球队、球员与场馆子导航。
 *
 * @author 林泽森 2413576
 * @author 谭锦睿 2412771
 * @date 2026-11-20
 */

use yii\helpers\Html;

$currentAction = Yii::$app->controller->action->id;

$sections = [
    'teams' => '国家队',
    'players' => '球员',
    'stadiums' => '场馆',
];

?>

<nav
    class="football-subnav"
    aria-label="探索世界杯栏目"
>

    <?php foreach ($sections as $action => $label): ?>

        <?php $isActive = $currentAction === $action; ?>

        <?= Html::a(
            Html::encode($label),
            ['/football/' . $action],
            [
                'class' => 'football-subnav__link'
                    . ($isActive ? ' is-active' : ''),
                'aria-current' => $isActive
                    ? 'page'
                    : null,
            ]
        ) ?>

    <?php endforeach; ?>

</nav>
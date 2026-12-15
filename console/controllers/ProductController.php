<?php

namespace console\controllers;

use yii\console\Controller;
use yii\console\ExitCode;
use backend\models\Stocksum;

/**
 * Console commands for product stock/reserve maintenance.
 */
class ProductController extends Controller
{
    /**
     * Set product reserve/loan quantity directly (e.g. php yii product/set-reserve 123 0).
     *
     * @param int $id Product ID
     * @param float $qty Target reserve quantity (default: 0)
     * @return int
     */
    public function actionSetReserve($id, $qty = 0)
    {
        $result = Stocksum::setReserveQty((int)$id, (float)$qty, 0);

        if (empty($result['success'])) {
            $this->stderr("ERROR: " . ($result['message'] ?? 'Unknown error') . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("SUCCESS: {$result['message']}\n");
        $this->stdout("Product ID   : {$result['product_id']} ({$result['product_name']})\n");
        $this->stdout("Target Qty   : {$result['target_qty']}\n");
        $this->stdout("Before       : stock_sum.reserv_qty={$result['before']['stock_sum_reserv']}, journal_res_qty={$result['before']['journal_res_qty']}, stock_qty={$result['before']['stock_qty']}\n");
        $this->stdout("After        : stock_sum.reserv_qty={$result['after']['stock_sum_reserv']}, journal_res_qty={$result['after']['journal_res_qty']}, stock_qty={$result['after']['stock_qty']}\n");
        if (!empty($result['created_docs'])) {
            $this->stdout("Balancing Doc: " . implode(', ', $result['created_docs']) . "\n");
        } else {
            $this->stdout("Balancing Doc: (none needed)\n");
        }

        return ExitCode::OK;
    }
}

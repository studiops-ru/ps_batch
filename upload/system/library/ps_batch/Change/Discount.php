<?php
namespace PsBatch\Change;

class Discount extends Rows
{
    protected function table(): string
    {
        return 'product_discount';
    }
}

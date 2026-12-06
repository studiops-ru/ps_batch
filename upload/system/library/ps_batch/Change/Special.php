<?php
namespace PsBatch\Change;

class Special extends Rows
{
    protected function table(): string
    {
        return 'product_special';
    }
}

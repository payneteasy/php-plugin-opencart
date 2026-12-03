<?php

class ModelPaymentPayneteasyForm extends Model
{
    /**
     * Create table for PaynetEasy payment ids
     */
    public function install()
    {
        $this->db->query
        ("
            CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "payneteasy_form_payment`
            (
                `paynet_id` VARCHAR(50) NOT NULL,
                `client_id` VARCHAR(50) NOT NULL,
                PRIMARY KEY (`paynet_id`)
            );
        ");
    }

    /**
     * The table of the payment ids is kept: payments in progress still find their order
     * after the module is installed again
     */
    public function uninstall()
    {
    }
}
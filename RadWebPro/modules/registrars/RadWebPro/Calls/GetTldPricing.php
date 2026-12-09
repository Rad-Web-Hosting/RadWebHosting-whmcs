<?php
declare(strict_types=1);
namespace ModulesGarden\DomainsReseller\Registrar\RadWebPro\Calls;
use ModulesGarden\DomainsReseller\Registrar\RadWebPro\Core\Call;
use ModulesGarden\DomainsReseller\Registrar\RadWebPro\Core\PricingFeed;
/** DPDS only; never falls back to the provider bulk endpoint. */
class GetTldPricing extends Call
{
    public $action = 'tlds/pricing';
    public $type = parent::TYPE_GET;
    public function process()
    {
        try { return PricingFeed::fetch(); }
        catch (\Throwable $e) { return ['error'=>'DPDS pricing unavailable or invalid']; }
    }
}

<?php
require_once __DIR__.'/Application/MarkingProviders.php';

/** Legacy entry points keep the merchant's existing settings, proof keys and UI. */
class TbankMarkingProviders extends \OpenCarter\Acquiring\Core\MarkingProviders {}
class TbankMarkingHttp extends \OpenCarter\Acquiring\Core\MarkingHttp {}

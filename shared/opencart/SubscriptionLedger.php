<?php
namespace OpenCarter\Acquiring\Core;
require_once __DIR__.'/OperationJournal.php';
require_once dirname(__DIR__).'/Core/Commerce.php';

/** One immutable agreement per local ID. A changed price or schedule requires new consent. */
final class SubscriptionLedger
{
    private $bank;
    private $db;
    private $proofs;
    private $journal;
    private $owner;

    public function __construct(SubscriptionProvider $bank,$db,$product,$owner)
    {
        $this->bank = $bank;
        $this->journal = new OperationJournal($db,$product.'_billing');
        $this->owner = $owner;
        $this->db = $db;
        $this->proofs = DB_PREFIX.$product.'_billing_proofs';
    }

    public function install()
    {
        $this->journal->install();
        $this->db->query("CREATE TABLE IF NOT EXISTS ".$this->proofs." (
            local_id INT UNSIGNED NOT NULL, period_no INT UNSIGNED NOT NULL,
            payment CHAR(64) NOT NULL UNIQUE, receipt CHAR(64) NOT NULL UNIQUE,
            PRIMARY KEY(local_id,period_no)) ENGINE=InnoDB");
    }

    public function enroll($local,array $request,$termsVersion,$firstDue)
    {
        if (!is_int($local) || $local<1 || !$termsVersion || !is_string($request['consent'] ?? null)
            || trim($request['consent'])==='' || !is_int($firstDue) || $firstDue<=time()
            || !in_array($request['billing'],['merchant','bank'],true) || $request['mode']!=='card') {
            throw new \DomainException('Проверьте согласие и условия подписки');
        }
        $plan = ['order'=>$local,'owner'=>$this->owner,'mode'=>$request['billing'],'consent'=>$request['consent'],
            'terms'=>$termsVersion,'accepted'=>time(),'amount'=>$request['amount'],'ref'=>$request['ref'],
            'schedule'=>$request['schedule'] ?? null,'due'=>$firstDue,'next'=>1,'active'=>false,'state'=>'enrolling'];
        $this->journal->save($plan);
        $reply = $this->bank->subscribe($request);
        if (empty($reply['operationId']) || Money::minor($reply['amount'] ?? '')!==$plan['amount']
            || ($reply['paymentLinkId'] ?? $plan['ref'])!==$plan['ref'] ||
            !filter_var($reply['paymentLink'] ?? '',FILTER_VALIDATE_URL) || strpos($reply['paymentLink'],'https://')!==0) {
            throw new \DomainException('Сверьте подключение подписки');
        }
        $plan['id'] = $reply['operationId'];
        $plan['state'] = 'awaiting';
        $this->journal->save($plan);
        return $reply['paymentLink'];
    }

    private function load($local)
    {
        $plan = $this->journal->get($local);
        if (!$plan || $plan['owner']!==$this->owner) throw new \DomainException('Профиль подписки изменился');
        return $plan;
    }

    public function refresh($local)
    {
        $plan = $this->load($local);
        if (empty($plan['id'])) throw new \DomainException('Нужна сверка подключения');
        $reply = $this->bank->subscription($plan['id']);
        $plan['state'] = $reply['status'] ?? 'unknown';
        $plan['active'] = empty($plan['revoked']) && $plan['state']==='Active';
        $this->journal->save($plan);
        return $plan['state'];
    }

    public function revoke($local)
    {
        $plan = $this->load($local);
        if (!empty($plan['revoked'])) return;
        $plan['revoked'] = time();
        $plan['active'] = false;
        $plan['state'] = 'stopped_locally';
        $this->journal->save($plan);
        if ($plan['mode']==='bank' && isset($plan['id'])) {
            $this->bank->cancelSchedule($plan['id']);
            if ($this->refresh($local)!=='Cancelled') throw new \DomainException('Отмена графика не подтверждена');
        }
    }

    public function run($local,$cycle)
    {
        $this->refresh($local);
        $plan = $this->load($local);
        return BillingCycle::run($this->bank,$plan,$cycle,function ($id,$period) use ($plan) {
            if (isset($plan['cycles'][$period])) return false;
            $plan['cycles'][$period] = ['submitted'=>time(),'state'=>'review'];
            $this->journal->save($plan);
            return true;
        });
    }

    /** Called only by the settlement adapter after independent payment AND receipt confirmation. */
    public function settle($local,$cycle,$movement,$amount,$document,$nextDue)
    {
        $plan = $this->load($local);
        if (!$movement || !$document || $amount!==$plan['amount'] || $cycle!==$plan['next'] ||
            ($plan['cycles'][$cycle]['state'] ?? '')!=='review' || !is_int($nextDue) || $nextDue<=$plan['due']) {
            throw new \DomainException('Проверьте платёж и чек периода');
        }
        foreach ($plan['cycles'] as $entry) {
            if (($entry['movement'] ?? null)===$movement || ($entry['document'] ?? null)===$document) {
                throw new \DomainException('Повторное подтверждение периода');
            }
        }
        // A crash after reservation can only resume with exactly the same evidence.
        $payment = hash('sha256',$this->owner.'|'.$movement);
        $receipt = hash('sha256',$this->owner.'|'.$document);
        $identity = 'local_id='.(int)$local.',period_no='.(int)$cycle;
        $this->db->query("INSERT IGNORE INTO ".$this->proofs." SET ".$identity.",payment='".$payment."',receipt='".$receipt."'");
        $found = $this->db->query("SELECT * FROM ".$this->proofs." WHERE local_id=".(int)$local." AND period_no=".(int)$cycle)->row;
        if (!$found || $found['payment']!==$payment || $found['receipt']!==$receipt) {
            throw new \DomainException('Подтверждение уже связано с другим периодом');
        }
        $plan['cycles'][$cycle] = ['state'=>'paid','movement'=>$movement,'document'=>$document]+$plan['cycles'][$cycle];
        $plan['next']++;
        $plan['due'] = $nextDue;
        $this->journal->save($plan);
    }
}

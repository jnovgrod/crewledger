<?php

declare(strict_types=1);

namespace OCA\CrewLedger\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method ?string getLocalityCodes()
 * @method void setLocalityCodes(?string $localityCodes)
 * @method ?string getStateCodes()
 * @method void setStateCodes(?string $stateCodes)
 * @method ?string getJobCodes()
 * @method void setJobCodes(?string $jobCodes)
 * @method ?int getLostCardDays()
 * @method void setLostCardDays(?int $lostCardDays)
 * @method ?string getCode()
 * @method void setCode(?string $code)
 * @method ?string getName()
 * @method void setName(?string $name)
 * @method ?string getShopPlace()
 * @method void setShopPlace(?string $shopPlace)
 * @method ?string getShopState()
 * @method void setShopState(?string $shopState)
 * @method ?int getPayPeriodDays()
 * @method void setPayPeriodDays(?int $payPeriodDays)
 * @method ?string getPayPeriodAnchor()
 * @method void setPayPeriodAnchor(?string $payPeriodAnchor)
 * @method ?string getCrewGroup()
 * @method void setCrewGroup(?string $crewGroup)
 * @method ?string getJobsFolder()
 * @method void setJobsFolder(?string $jobsFolder)
 * @method ?bool getTalkAuto()
 * @method void setTalkAuto(?bool $talkAuto)
 * @method ?string getQuotePrefix()
 * @method void setQuotePrefix(?string $quotePrefix)
 * @method ?string getQuotesFolder()
 * @method void setQuotesFolder(?string $quotesFolder)
 * @method ?string getEstimateTemplate()
 * @method void setEstimateTemplate(?string $estimateTemplate)
 * @method ?string getQuoteSubfolders()
 * @method ?string getQuotingCode()
 * @method ?string getReceiptsFolder()
 * @method void setReceiptsFolder(?string $receiptsFolder)
 * @method ?string getCards()
 * @method void setCards(?string $cards)
 * @method ?string getTimeoffChat()
 * @method void setTimeoffChat(?string $timeoffChat)
 * @method void setQuotingCode(?string $quotingCode)
 * @method void setQuoteSubfolders(?string $quoteSubfolders)
 * @method ?string getSalesRepName()
 * @method void setSalesRepName(?string $salesRepName)
 */
class Company extends Entity implements JsonSerializable {
	protected $code = null;
	protected $name = null;
	protected $shopPlace = null;
	protected $shopState = null;
	protected $payPeriodDays = null;
	protected $payPeriodAnchor = null;
	protected $crewGroup = null;
	protected $jobsFolder = null;
	protected $talkAuto = null;
	protected $quotePrefix = null;
	protected $quotesFolder = null;
	protected $estimateTemplate = null;
	protected $quoteSubfolders = null;
	protected $quotingCode = null;
	protected $timeoffChat = null;
	protected $cards = null;
	protected $receiptsFolder = null;
	protected $jobNumbering = null;
	protected $salesRefPrefix = null;
	protected $crewFolders = null;
	protected $deckBoards = null;
	protected $deckStacks = null;
	protected $quoteDigits = null;
	protected $lostCardDays = null;
	protected $jobCodes = null;
	protected $stateCodes = null;
	protected $localityCodes = null;

	protected $salesRepName = null;
	public function __construct() {
		$this->addType('salesRepName', 'string');
		$this->addType('code', 'string');
		$this->addType('name', 'string');
		$this->addType('shopPlace', 'string');
		$this->addType('shopState', 'string');
		$this->addType('payPeriodDays', 'integer');
		$this->addType('payPeriodAnchor', 'string');
		$this->addType('crewGroup', 'string');
		$this->addType('jobsFolder', 'string');
		$this->addType('talkAuto', 'boolean');
		$this->addType('quotePrefix', 'string');
		$this->addType('quotesFolder', 'string');
		$this->addType('estimateTemplate', 'string');
		$this->addType('receiptsFolder', 'string');
		$this->addType('cards', 'string');
		$this->addType('timeoffChat', 'string');
		$this->addType('quotingCode', 'string');
		$this->addType('quoteSubfolders', 'string');
		$this->addType('jobNumbering', 'string');
		$this->addType('salesRefPrefix', 'string');
		$this->addType('crewFolders', 'string');
		$this->addType('deckBoards', 'string');
		$this->addType('deckStacks', 'string');
		$this->addType('quoteDigits', 'integer');
		$this->addType('lostCardDays', 'integer');
		$this->addType('jobCodes', 'string');
		$this->addType('stateCodes', 'string');
		$this->addType('localityCodes', 'string');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'code' => $this->code,
			'name' => $this->name,
			'shopPlace' => $this->shopPlace,
			'shopState' => $this->shopState,
			'payPeriodDays' => $this->payPeriodDays,
			'payPeriodAnchor' => $this->payPeriodAnchor,
			'crewGroup' => $this->crewGroup,
			'jobsFolder' => $this->jobsFolder,
			'talkAuto' => $this->talkAuto,
			'quotePrefix' => $this->quotePrefix,
			'quotesFolder' => $this->quotesFolder,
			'estimateTemplate' => $this->estimateTemplate,
			'quoteSubfolders' => $this->quoteSubfolders,
			'quotingCode' => $this->quotingCode,
			'timeoffChat' => $this->timeoffChat,
			'cards' => $this->cards,
			'receiptsFolder' => $this->receiptsFolder,
			'jobNumbering' => $this->jobNumbering,
			'salesRefPrefix' => $this->salesRefPrefix,
			'crewFolders' => $this->crewFolders,
			'deckBoards' => $this->deckBoards,
			'deckStacks' => $this->deckStacks,
			'quoteDigits' => $this->quoteDigits,
			'lostCardDays' => $this->lostCardDays,
			'jobCodes' => $this->jobCodes,
			'stateCodes' => $this->stateCodes,
			'localityCodes' => $this->localityCodes,
			'salesRepName' => $this->salesRepName,
		];
	}
}

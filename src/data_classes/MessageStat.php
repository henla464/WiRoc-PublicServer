<?php
use Swagger\Annotations as SWG;

/**
 * @SWG\Definition(
 *   definition="NewMessageStat",
 *   type="object",
 *   required={"BTAddress", "adapterInstance", "messageType", "status", "noOfMessages"},
 *   @SWG\Property(property="messageId", type="string"),
 *   @SWG\Property(property="siCardNumber", type="integer"),
 *   @SWG\Property(property="stationNumber", type="integer"),
 *   @SWG\Property(property="punchTime", type="integer"),
 *   @SWG\Property(property="punchNumber", type="integer")
 * )
 */
class MessageStat
{
	public static $tableName = 'MessageStats';
		
    public $id;
     /**
     * @SWG\Property()
     * @var string
     */
    public $BTAddress;
    /**
     * @var string
     * @SWG\Property()
     */
    public $adapterInstance;
    /**
     * @var string
     * @SWG\Property()
     */
    public $messageType;
    /**
     * @var string
     * @SWG\Property()
     */
    public $status;
    /**
     * @var integer
     * @SWG\Property()
     */
    public $noOfMessages;
    /**
     * @var string
     * @SWG\Property()
     */
    public $messageId;
    /**
     * @var integer
     * @SWG\Property()
     */
    public $siCardNumber;
    /**
     * @var integer
     * @SWG\Property()
     */
    public $stationNumber;
    /**
     * @var integer
     * @SWG\Property()
     */
    public $punchTime;
    /**
     * @var integer
     * @SWG\Property()
     */
    public $punchNumber;

	public $updateTime;
    public $createdTime;
}

/**
 *  @SWG\Definition(
 *   definition="MessageStat",
 *   type="object",
 *   allOf={
 *       @SWG\Schema(ref="#/definitions/NewMessageStat"),
 *       @SWG\Schema(
 *           required={"id", "BTAddress", "adapterInstance", "messageType", "status", "noOfMessages", "createdTime"},
 *           @SWG\Property(property="id", format="integer", type="integer"),
 * 			 @SWG\Property(property="updateTime", format="date-time", type="string"),
 * 			 @SWG\Property(property="createdTime", format="date-time", type="string")
 *       )
 *   }
 * )
 */


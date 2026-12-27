<?php
use Swagger\Annotations as SWG;

/**
 * @SWG\Definition(definition="NewMeshState", type="object", required={"BTAddress", "snapshotTime"})
 */
class MeshState
{
    public static $tableName = 'MeshStates';

    public $id;
    /** @SWG\Property() @var string */
    public $BTAddress;
    /** @SWG\Property() @var string */
    public $deviceId;
    /** @SWG\Property() @var integer */
    public $snapshotTime;
    /** @SWG\Property() @var boolean */
    public $isRoot;
    /** @SWG\Property() @var integer */
    public $addr;
    /** @SWG\Property() @var integer */
    public $state;
    /** @SWG\Property() @var integer */
    public $parentAddr;
    /** @SWG\Property() @var integer */
    public $hopCount;
    /** @SWG\Property() @var integer */
    public $pathCost;
    /** @SWG\Property() @var integer */
    public $neighbourCount;
    /** @SWG\Property() @var integer */
    public $transmitQueue;
    /** @SWG\Property() @var integer */
    public $txOk;
    /** @SWG\Property() @var integer */
    public $txBusy;
    /** @SWG\Property() @var integer */
    public $allocatedAddresses;
    /** @SWG\Property() @var integer */
    public $epoch;
    /** @SWG\Property() @var integer */
    public $allocVersion;
    /** @SWG\Property() @var number */
    public $overheadPercent;
    /** @SWG\Property() @var integer */
    public $ackTimeoutMs;
    /** @SWG\Property() @var boolean */
    public $standby;
    /** @SWG\Property() @var integer */
    public $unknownType;
    /** @SWG\Property() @var string */
    public $unknownDeviceId;
    /** @SWG\Property() @var integer */
    public $unknownLastHop;
    /** @SWG\Property() @var integer */
    public $unknownRssi;
    /** @SWG\Property() @var integer */
    public $unknownSnr;
    /** @SWG\Property() @var integer */
    public $unknownAgeMs;
    /** @SWG\Property() @var integer */
    public $txHost;
    /** @SWG\Property() @var integer */
    public $rxDownlink;
    /** @SWG\Property() @var integer */
    public $unknownSrc;
    /** @SWG\Property() @var integer */
    public $unknownPlen;
    /** @SWG\Property() @var integer */
    public $demodFloorX10;
    /** @SWG\Property() @var integer */
    public $parentSnrX10;
    public $updateTime;
    public $createdTime;
}

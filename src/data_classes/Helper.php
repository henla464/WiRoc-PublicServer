<?php
use Doctrine\Common\Annotations\AnnotationReader;
require_once('CommandResponse.php');

class Helper
{
	public $container;
	private $db;
	
    function __construct($c) {
       $this->container = $c;
       $this->db = $c->get('db');
    }
    
    private function GetSetAndValues($objectName, $objectArray) {
		$annotationReader = new AnnotationReader();
		
		$obj = new $objectName();
		$reflectionObject = new ReflectionObject($obj);
		$allPropertiesOfObject = $reflectionObject->getProperties();
		
		$values = [];
		$set = "";
		foreach ($allPropertiesOfObject AS $prop) {
			$propertyAnnotations = $annotationReader->getPropertyAnnotations($prop);
			if (sizeof($propertyAnnotations) > 0) {
				if (array_key_exists($prop->name, $objectArray)) {
					$set.="`".str_replace("`", "``", $prop->name)."`". "=:$prop->name, ";
					$values[$prop->name] = $objectArray[$prop->name];
				}
			}
		}
		return array("set"=>$set, "values"=>$values);
	}
	
	public function getSort($objectName, $request) {
		$returnSortString = '';
		$queryParams = $request->getQueryParams();
		$sort = $queryParams['sort'];
		$columns = explode(",", trim($sort));
		$properties = get_object_vars(new $objectName);
		
		foreach ($columns AS $column) {
			$columnAndSort = explode(" ", trim($column));
			$columnOnly = trim($columnAndSort[0]);
			$sortOnly = ' asc';
			if (sizeof($columnAndSort) > 1 and strtolower(trim($columnAndSort[1])) == 'desc') {
				$sortOnly = ' desc';
			}
			if (array_key_exists($columnOnly,$properties)) {
				$returnSortString .= "$columnOnly$sortOnly, ";
			}
		}
		if ($returnSortString == '') {
			return '';
		}
		return substr(" order by $returnSortString", 0, -2);
	}
	
	public function getLimit($request) {
		$limit = $request->getQueryParams()['limit'] ?? '';
		if (trim($limit) != '' && ctype_digit($limit)) {
			return "LIMIT " . $limit;
		}
		return '';
	}

	public function getCreatedTimeLimit($request) {
		$limitSeconds = $request->getQueryParams()['limitToCreatedTimeWithinSeconds'] ?? '';
		if (trim($limitSeconds) != '' && ctype_digit($limitSeconds)) {
			return "createdTime >= NOW() - INTERVAL " . $limitSeconds . " SECOND";
		}
		return '';
	}
	
	
    
    public function GetAll($objectName, $tableName, $request) {
		$sort = $this->getSort($objectName, $request);
		$limit = $this->getLimit($request);
		$stmt = $this->db->prepare("SELECT * FROM $tableName$sort $limit");
		$stmt->execute();
		return $stmt->fetchAll(PDO::FETCH_CLASS, $objectName);
	}
	
	public function GetAllBySql($objectName, $sql, $values) {
		$stmt = $this->db->prepare($sql);
		$stmt->execute($values);
		return $stmt->fetchAll(PDO::FETCH_CLASS, $objectName);
	}
    
    public function Get($objectName, $tableName, $id) {
		$stmt = $this->db->prepare("SELECT * FROM $tableName WHERE id = :id");
		$stmt->execute(['id' => $id]);
		$stmt->setFetchMode(PDO::FETCH_CLASS, $objectName);
		$obj = $stmt->fetch();
		return $obj;
	}
	
	public function GetBySql($objectName, $sql, $values) {
		$stmt = $this->db->prepare($sql);
		$stmt->execute($values);
		$stmt->setFetchMode(PDO::FETCH_CLASS, $objectName);
		$obj = $stmt->fetch();
		return $obj;
	}
	
	public function Insert($objectName, $objectArray, $tableName) {
		$setAndValues = $this->GetSetAndValues($objectName, $objectArray);
		$set = $setAndValues["set"];
		$values = $setAndValues["values"];
		$stmt = $this->db->prepare("INSERT INTO $tableName SET $set `createdTime` = NOW()");
		$stmt->execute($values);
		return $this->db->lastInsertId();
	}

	public function InsertOrUpdate($objectName, $objectArray, $tableName, $selectSQL, $objectArrayForSelect) {
		$device = $this->GetBySql($objectName, $selectSQL, $objectArrayForSelect);
		if ($device) {
			$id = $device->id;
			$this->Update($objectName, $objectArray, $tableName, $id);
			return $id;
		} else {
			return $this->Insert($objectName, $objectArray, $tableName);
		}
	}
    
    public function Update($objectName, $objectArray, $tableName, $id) {
		$setAndValues = $this->GetSetAndValues($objectName, $objectArray);
		$set = $setAndValues["set"];
		$values = $setAndValues["values"];
		$values['id'] = $id;
		$stmt = $this->db->prepare("UPDATE $tableName SET $set `updateTime` = NOW() WHERE id = :id");
		$stmt->execute($values);
	}
	
	public function UpdateByBTAddress($objectName, $objectArray, $tableName, $btAddress) {
		$setAndValues = $this->GetSetAndValues($objectName, $objectArray);
		$set = $setAndValues["set"];
		$values = $setAndValues["values"];
		$values['btAddress'] = $btAddress;
		$stmt = $this->db->prepare("UPDATE $tableName SET $set `updateTime` = NOW() WHERE BTAddress = :btAddress");
		$stmt->execute($values);
	}

	
	public function RunSql($sql, $values) {
		$stmt = $this->db->prepare($sql);
		$stmt->execute($values);
	}
	
	
	public function Delete($id, $tableName) {
		$stmt = $this->db->prepare("DELETE FROM $tableName WHERE id = :id");
		$stmt->execute(['id'=>$id]);
	}
	
	public function DeleteBySql($sql, $values) {
		$stmt = $this->db->prepare($sql);
		$stmt->execute($values);
	}
	
	public function CreateTables() {
		
		/*$sql = 'DROP TABLE WiRocBLEAPIReleaseUpgradeScripts';
		$stmt = $this->db->query($sql);
		$sql = 'DROP TABLE WiRocPython2ReleaseUpgradeScripts';
		$stmt = $this->db->query($sql);
		$sql = 'DROP TABLE WiRocPython2Releases';
		$stmt = $this->db->query($sql);
		$sql = 'DROP TABLE WiRocBLEAPIReleases';
		$stmt = $this->db->query($sql);
		$sql = 'DROP TABLE ReleaseStatuses';
		$stmt = $this->db->query($sql);
		$sql = 'DROP TABLE DeviceStatuses';
		$stmt = $this->db->query($sql);
		$sql = 'DROP TABLE MessageStats';
		$stmt = $this->db->query($sql);
		$sql = 'DROP TABLE Devices';
		$stmt = $this->db->query($sql);
		$sql = 'DROP TABLE Competitions';
		$stmt = $this->db->query($sql);
		*/
		//$sql = 'DROP TABLE Users';
		//$stmt = $this->db->query($sql);
		
		$sql = 'ALTER TABLE Devices ADD COLUMN IF NOT EXISTS releaseStatusKeyName varchar(50)';
		$stmt = $this->db->query($sql);

		$sql = 'CREATE TABLE IF NOT EXISTS Competitions (id int NOT NULL AUTO_INCREMENT, name varchar(50), createdTime datetime, updateTime datetime, PRIMARY KEY (id))';
		$stmt = $this->db->query($sql);
		
		$sql = 'CREATE TABLE IF NOT EXISTS Devices (id int NOT NULL AUTO_INCREMENT, BTAddress varchar(50), headBTAddress varchar(50), description varchar(255), 
				name varchar(50), nameUpdateTime datetime, relayPathNo int, competitionId int, competitionIdSetByUserId int,
				batteryIsLow boolean, batteryIsLowTime datetime, batteryIsLowReceived boolean, batteryIsLowReceivedTime datetime,
				wirocPythonVersion varchar(20), wirocBLEAPIVersion varchar(20), hardwareVersion varchar(20), releaseStatusKeyName varchar(50), reportTime datetime, connectedToInternetTime datetime, updateTime datetime, 
				createdTime datetime, FOREIGN KEY(competitionId) REFERENCES Competitions(id), PRIMARY KEY (id))';
		$stmt = $this->db->query($sql);
		$sql = 'CREATE TABLE IF NOT EXISTS DeviceStatuses (id int NOT NULL AUTO_INCREMENT, BTAddress varchar(50), batteryLevel int, siStationNumber int, noOfLoraMsgSentNotAcked int, allLoraPunchesSentOK boolean, internalSRRREDEnabled boolean,
            internalSRRREDAckEnabled boolean, internalSRRBLUEEnabled boolean, internalSRRBLUEAckEnabled boolean, SRRDongleREDFound boolean, SRRDongleREDAckEnabled boolean, SRRDongleBLUEFound boolean, SRRDongleBLUEAckEnabled boolean, internalSRRREDDirection boolean,
            internalSRRBLUEDirection boolean, tcpIPSirapEnabled boolean, serialPortBaudRate boolean, serialPortDirection boolean, siMasterConnectedOnUSB1 boolean, siMasterConnectedOnUSB2 boolean, updateTime datetime, createdTime datetime, PRIMARY KEY (id))';
		$stmt = $this->db->query($sql);
		$sql = 'CREATE TABLE IF NOT EXISTS MessageStats (id int NOT NULL AUTO_INCREMENT, BTAddress varchar(50), adapterInstance varchar(50),
				messageType varchar(50), status varchar(50), noOfMessages int, createdTime datetime, updateTime datetime, PRIMARY KEY (id))';
		$stmt = $this->db->query($sql);

	
		$sql = 'CREATE TABLE IF NOT EXISTS Users (id int NOT NULL AUTO_INCREMENT, email varchar(255) UNIQUE NOT NULL, hashedPassword varchar(255), createdTime datetime, updateTime datetime, isAdmin boolean, recoveryGuid varchar(50), recoveryTime datetime, deletionGuid varchar(50), deletionTime datetime, PRIMARY KEY (id))';
		$stmt = $this->db->query($sql);
		$sql = 'UPDATE Users SET isAdmin = 1 WHERE email="laselase@gmail.com"';
		$stmt = $this->db->query($sql);
		

		$sql = 'CREATE TABLE IF NOT EXISTS ReleaseStatuses (id int NOT NULL AUTO_INCREMENT, displayName varchar(50), keyName varchar(50), sortOrder int, createdTime datetime, updateTime datetime, PRIMARY KEY (id))';
		$stmt = $this->db->query($sql);

		/*
		$sql = 'INSERT INTO ReleaseStatuses VALUES(NULL, "Development", "DEV", 0, NOW(), NULL)';
		$stmt = $this->db->query($sql);
		$sql = 'INSERT INTO ReleaseStatuses VALUES(NULL, "Beta", "BETA", 5, NOW(), NULL)';
		$stmt = $this->db->query($sql);
		$sql = 'INSERT INTO ReleaseStatuses VALUES(NULL, "Production", "PROD", 10, NOW(), NULL)';
		$stmt = $this->db->query($sql);
		*/

		$sql = 'CREATE TABLE IF NOT EXISTS WiRocPython2Releases (id int NOT NULL AUTO_INCREMENT, releaseName varchar(50), versionNumber nvarchar(10), releaseStatusId int, minHWVersion int, minHWRevision int, maxHWVersion int, 
				maxHWRevision int, releaseNote varchar(500), md5HashOfReleaseFile varchar(32), createdTime datetime, updateTime datetime, FOREIGN KEY(releaseStatusId) REFERENCES ReleaseStatuses(id), PRIMARY KEY (id))';
		$stmt = $this->db->query($sql);
		$sql = 'CREATE TABLE IF NOT EXISTS WiRocBLEAPIReleases (id int NOT NULL AUTO_INCREMENT, releaseName varchar(50), versionNumber nvarchar(10), releaseStatusId int, minHWVersion int, minHWRevision int, maxHWVersion int, 
				maxHWRevision int, releaseNote varchar(500), md5HashOfReleaseFile varchar(32), createdTime datetime, updateTime datetime, FOREIGN KEY(releaseStatusId) REFERENCES ReleaseStatuses(id), PRIMARY KEY (id))';
		$stmt = $this->db->query($sql);
		$sql = 'CREATE TABLE IF NOT EXISTS WiRocBLEAPIReleaseUpgradeScripts (id int NOT NULL AUTO_INCREMENT, releaseId int,  scriptText varchar(5000), scriptNote varchar(255), createdTime datetime, 
				updateTime datetime, FOREIGN KEY(releaseId) REFERENCES WiRocBLEAPIReleases(id), PRIMARY KEY (id))';
		$stmt = $this->db->query($sql);
		$sql = 'CREATE TABLE IF NOT EXISTS WiRocPython2ReleaseUpgradeScripts (id int NOT NULL AUTO_INCREMENT, releaseId int,  scriptText varchar(5000), scriptNote varchar(255), createdTime datetime, 
				updateTime datetime, FOREIGN KEY(releaseId) REFERENCES WiRocPython2Releases(id), PRIMARY KEY (id))';
		$stmt = $this->db->query($sql);

		$sql = 'CREATE TABLE IF NOT EXISTS DeviceAccesses (id int NOT NULL AUTO_INCREMENT, BTAddress varchar(50) NOT NULL, UserId int NOT NULL,
				GrantedAt datetime, GrantedByUserId int, updateTime datetime, createdTime datetime, PRIMARY KEY (id),
				UNIQUE INDEX idx_deviceaccess_btaddress_userid (BTAddress, UserId))';
		$stmt = $this->db->query($sql);
		

			$sql = 'CREATE TABLE IF NOT EXISTS McpTokens (id int NOT NULL AUTO_INCREMENT, UserId int NOT NULL, name varchar(50), tokenHash char(64) NOT NULL,
					lastUsedTime datetime, updateTime datetime, createdTime datetime, PRIMARY KEY (id),
					UNIQUE INDEX idx_mcptokens_tokenhash (tokenHash), INDEX idx_mcptokens_userid (UserId))';
			$stmt = $this->db->query($sql);

			$sql = 'CREATE TABLE IF NOT EXISTS CompetitionAccesses (id int NOT NULL AUTO_INCREMENT, competitionId int NOT NULL, UserId int NOT NULL,
					GrantedAt datetime, GrantedByUserId int, updateTime datetime, createdTime datetime, PRIMARY KEY (id),
					UNIQUE INDEX idx_competitionaccess_competition_userid (competitionId, UserId))';
			$stmt = $this->db->query($sql);

			$sql = 'CREATE TABLE IF NOT EXISTS Controls (id int NOT NULL AUTO_INCREMENT, competitionId int NOT NULL, controlNumber int NOT NULL,
					name varchar(50), description varchar(255), updateTime datetime, createdTime datetime,
					FOREIGN KEY(competitionId) REFERENCES Competitions(id), PRIMARY KEY (id),
					UNIQUE INDEX idx_controls_competition_controlnumber (competitionId, controlNumber))';
			$stmt = $this->db->query($sql);

			$sql = 'ALTER TABLE Competitions ADD COLUMN IF NOT EXISTS createdByUserId int';
			$stmt = $this->db->query($sql);

			$sql = 'ALTER TABLE Devices ADD COLUMN IF NOT EXISTS controlId int';
			$stmt = $this->db->query($sql);

			$sql = 'ALTER TABLE Controls ADD COLUMN IF NOT EXISTS mapX double';
			$stmt = $this->db->query($sql);
			$sql = 'ALTER TABLE Controls ADD COLUMN IF NOT EXISTS mapY double';
			$stmt = $this->db->query($sql);

			$sql = "ALTER TABLE Controls ADD COLUMN IF NOT EXISTS controlType varchar(20) DEFAULT 'Control'";
			$stmt = $this->db->query($sql);

			try { $this->db->exec("DROP INDEX idx_controls_competition_controlnumber ON Controls"); } catch (\Exception $e) {}
			try { $this->db->exec("DROP INDEX idx_controls_competition_controlnumber_v2 ON Controls"); } catch (\Exception $e) {}
			try { $this->db->exec("CREATE UNIQUE INDEX idx_controls_competition_controlnumber_v2 ON Controls (competitionId, controlType, controlNumber)"); } catch (\Exception $e) {}
			try { $this->db->exec("UPDATE Controls SET controlType = 'Control' WHERE controlType IS NULL OR controlType = ''"); } catch (\Exception $e) {}


			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS mapScale double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS mapScaleRatio int";
			$stmt = $this->db->query($sql);

			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP1X double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP1Y double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP1Lat double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP1Lng double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP2X double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP2Y double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP2Lat double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP2Lng double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dP1Lat double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dP1Lng double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dP2Lat double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dP2Lng double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dGridSize int";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitTheta double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitPhi double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitDist double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitTargetX double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitTargetY double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitTargetZ double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS satLat double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS satLng double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS satZoom int";
			$stmt = $this->db->query($sql);
			$sql = 'CREATE TABLE IF NOT EXISTS CompetitionMaps (id int NOT NULL AUTO_INCREMENT, competitionId int NOT NULL,
					originalFileName varchar(255), storedFileName varchar(255), fileType varchar(10),
					defaultZoom int, defaultCenterX double, defaultCenterY double,
					updateTime datetime, createdTime datetime,
					FOREIGN KEY(competitionId) REFERENCES Competitions(id), PRIMARY KEY (id),
					UNIQUE INDEX idx_competitionmaps_competitionid (competitionId))';
			$stmt = $this->db->query($sql);

			$sql = 'ALTER TABLE Devices ADD COLUMN IF NOT EXISTS lastPollTime datetime';
			$stmt = $this->db->query($sql);
			$sql = 'ALTER TABLE Devices ADD COLUMN IF NOT EXISTS availableCommands text';
			$stmt = $this->db->query($sql);
			$sql = 'ALTER TABLE Devices ADD COLUMN IF NOT EXISTS availableCommandsTime datetime';
			$stmt = $this->db->query($sql);

			$sql = "CREATE TABLE IF NOT EXISTS DeviceCommands (id int NOT NULL AUTO_INCREMENT, competitionId int NOT NULL,
					targetBTAddress varchar(50) NOT NULL, pollerBTAddress varchar(50), commandName varchar(100) NOT NULL,
					path varchar(100) NOT NULL, isIdempotent boolean NOT NULL DEFAULT 0, params text,
					status varchar(20) NOT NULL DEFAULT 'pending', resultStatus int, resultText text, createdByUserId int,
					deliveredTime datetime, resultTime datetime, updateTime datetime, createdTime datetime,
					FOREIGN KEY(competitionId) REFERENCES Competitions(id), PRIMARY KEY (id))";
			$stmt = $this->db->query($sql);

			$sql = "CREATE TABLE IF NOT EXISTS DevicePollerLinks (id int NOT NULL AUTO_INCREMENT, pollerBTAddress varchar(50) NOT NULL,
					targetBTAddress varchar(50) NOT NULL, lastSuccessTime datetime, lastFailureTime datetime,
					updateTime datetime, createdTime datetime, PRIMARY KEY (id),
					UNIQUE INDEX idx_devicepollerlinks_poller_target (pollerBTAddress, targetBTAddress))";
			$stmt = $this->db->query($sql);

		$res = new CommandResponse();
		$res->code = 0;
		$res->message = "Tables created";
		return $res;
	}

	public function UpdateDatabaseSchema() {
        $columns = [
	    "hardwareVersion varchar(20)",
	    "publicIPAddress varchar(45)",
	    "localIPAddress varchar(45)",
	    "ipAddressTime datetime"
        ];
        foreach ($columns as $col) {
            $sql = "ALTER TABLE Devices ADD COLUMN IF NOT EXISTS $col";
            $stmt = $this->db->query($sql);
        }

        $sql = "ALTER TABLE Users ADD COLUMN IF NOT EXISTS deletionGuid varchar(50)";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE Users ADD COLUMN IF NOT EXISTS deletionTime datetime";
        $stmt = $this->db->query($sql);

        $sql = "ALTER TABLE MessageStats ADD COLUMN IF NOT EXISTS messageId varchar(50)";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MessageStats ADD COLUMN IF NOT EXISTS siCardNumber int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MessageStats ADD COLUMN IF NOT EXISTS stationNumber int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MessageStats ADD COLUMN IF NOT EXISTS punchTime int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MessageStats ADD COLUMN IF NOT EXISTS punchNumber int";
        $stmt = $this->db->query($sql);

        $sql = "CREATE TABLE IF NOT EXISTS DeviceAccesses (id int NOT NULL AUTO_INCREMENT, BTAddress varchar(50) NOT NULL, UserId int NOT NULL,
                GrantedAt datetime, GrantedByUserId int, updateTime datetime, createdTime datetime, PRIMARY KEY (id),
                UNIQUE INDEX idx_deviceaccess_btaddress_userid (BTAddress, UserId))";
        $stmt = $this->db->query($sql);

        $sql = 'CREATE TABLE IF NOT EXISTS CompetitionAccesses (id int NOT NULL AUTO_INCREMENT, competitionId int NOT NULL, UserId int NOT NULL,
                GrantedAt datetime, GrantedByUserId int, updateTime datetime, createdTime datetime, PRIMARY KEY (id),
                UNIQUE INDEX idx_competitionaccess_competition_userid (competitionId, UserId))';
        $stmt = $this->db->query($sql);

        $sql = 'CREATE TABLE IF NOT EXISTS McpTokens (id int NOT NULL AUTO_INCREMENT, UserId int NOT NULL, name varchar(50), tokenHash char(64) NOT NULL,
                lastUsedTime datetime, updateTime datetime, createdTime datetime, PRIMARY KEY (id),
                UNIQUE INDEX idx_mcptokens_tokenhash (tokenHash), INDEX idx_mcptokens_userid (UserId))';
        $stmt = $this->db->query($sql);

        $sql = 'CREATE TABLE IF NOT EXISTS Controls (id int NOT NULL AUTO_INCREMENT, competitionId int NOT NULL, controlNumber int NOT NULL,
                name varchar(50), description varchar(255), updateTime datetime, createdTime datetime,
                FOREIGN KEY(competitionId) REFERENCES Competitions(id), PRIMARY KEY (id),
                UNIQUE INDEX idx_controls_competition_controlnumber (competitionId, controlNumber))';
        $stmt = $this->db->query($sql);

        $columns2 = [
            "createdByUserId int",
            "controlId int"
        ];
        foreach ($columns2 as $col) {
            $sql = "ALTER TABLE Devices ADD COLUMN IF NOT EXISTS $col";
            $stmt = $this->db->query($sql);
        }
        $sql = "ALTER TABLE Competitions ADD COLUMN IF NOT EXISTS createdByUserId int";
        $stmt = $this->db->query($sql);

        $sql = 'CREATE TABLE IF NOT EXISTS CompetitionMaps (id int NOT NULL AUTO_INCREMENT, competitionId int NOT NULL,
                originalFileName varchar(255), storedFileName varchar(255), fileType varchar(10),
                defaultZoom int, defaultCenterX double, defaultCenterY double,
                updateTime datetime, createdTime datetime,
                FOREIGN KEY(competitionId) REFERENCES Competitions(id), PRIMARY KEY (id),
                UNIQUE INDEX idx_competitionmaps_competitionid (competitionId))';
        $stmt = $this->db->query($sql);

        $sql = "ALTER TABLE Controls ADD COLUMN IF NOT EXISTS mapX double";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE Controls ADD COLUMN IF NOT EXISTS mapY double";
        $stmt = $this->db->query($sql);

        $sql = "ALTER TABLE Controls ADD COLUMN IF NOT EXISTS controlType varchar(20) DEFAULT 'Control'";
        $stmt = $this->db->query($sql);

        // Recreate unique index to include controlType
        try { $this->db->exec("DROP INDEX idx_controls_competition_controlnumber ON Controls"); } catch (\Exception $e) {}
        try { $this->db->exec("DROP INDEX idx_controls_competition_controlnumber_v2 ON Controls"); } catch (\Exception $e) {}
        try { $this->db->exec("CREATE UNIQUE INDEX idx_controls_competition_controlnumber_v2 ON Controls (competitionId, controlType, controlNumber)"); } catch (\Exception $e) {}
        try { $this->db->exec("UPDATE Controls SET controlType = 'Control' WHERE controlType IS NULL OR controlType = ''"); } catch (\Exception $e) {}

        $sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS mapScale double";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS mapScaleRatio int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP1X double";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP1Y double";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP1Lat double";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP1Lng double";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP2X double";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP2Y double";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP2Lat double";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS georefP2Lng double";
        $stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dP1Lat double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dP1Lng double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dP2Lat double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dP2Lng double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dGridSize int";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitTheta double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitPhi double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitDist double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitTargetX double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitTargetY double";
			$stmt = $this->db->query($sql);
			$sql = "ALTER TABLE CompetitionMaps ADD COLUMN IF NOT EXISTS terrain3dOrbitTargetZ double";
			$stmt = $this->db->query($sql);

        $sql = 'CREATE TABLE IF NOT EXISTS MeshTopologies (id int NOT NULL AUTO_INCREMENT, BTAddress varchar(50) NOT NULL,
                snapshotTime bigint, isRoot tinyint NOT NULL DEFAULT 0, nodes longtext,
                updateTime datetime, createdTime datetime, PRIMARY KEY (id),
                UNIQUE INDEX idx_meshtopologies_btaddress (BTAddress))';
        $stmt = $this->db->query($sql);

        $sql = 'CREATE TABLE IF NOT EXISTS MeshStates (id int NOT NULL AUTO_INCREMENT, BTAddress varchar(50) NOT NULL,
                snapshotTime bigint, isRoot tinyint NOT NULL DEFAULT 0, addr int, state int, parentAddr int,
                hopCount int, pathCost int, neighbourCount int, transmitQueue int, txOk int, txBusy int,
                allocatedAddresses int,
                epoch int, overheadPercent double, ackTimeoutMs int, standby tinyint NOT NULL DEFAULT 0,
                updateTime datetime, createdTime datetime, PRIMARY KEY (id),
                UNIQUE INDEX idx_meshstates_btaddress (BTAddress))';
        $stmt = $this->db->query($sql);

        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS txOk int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS txBusy int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS allocVersion int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS deviceId varchar(12)";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS unknownType int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS unknownDeviceId varchar(12)";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS unknownLastHop int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS unknownRssi int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS unknownSnr int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS unknownAgeMs bigint";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS txHost int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS rxDownlink int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS unknownSrc int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS unknownPlen int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS demodFloorX10 int";
        $stmt = $this->db->query($sql);
        $sql = "ALTER TABLE MeshStates ADD COLUMN IF NOT EXISTS parentSnrX10 int";
        $stmt = $this->db->query($sql);

        $columns3 = [
            "lastPollTime datetime",
            "availableCommands text",
            "availableCommandsTime datetime"
        ];
        foreach ($columns3 as $col) {
            $sql = "ALTER TABLE Devices ADD COLUMN IF NOT EXISTS $col";
            $stmt = $this->db->query($sql);
        }

        $sql = "CREATE TABLE IF NOT EXISTS DeviceCommands (id int NOT NULL AUTO_INCREMENT, competitionId int NOT NULL,
                targetBTAddress varchar(50) NOT NULL, pollerBTAddress varchar(50), commandName varchar(100) NOT NULL,
                path varchar(100) NOT NULL, isIdempotent boolean NOT NULL DEFAULT 0, params text,
                status varchar(20) NOT NULL DEFAULT 'pending', resultStatus int, resultText text, createdByUserId int,
                deliveredTime datetime, resultTime datetime, updateTime datetime, createdTime datetime,
                FOREIGN KEY(competitionId) REFERENCES Competitions(id), PRIMARY KEY (id))";
        $stmt = $this->db->query($sql);

        $sql = "CREATE TABLE IF NOT EXISTS DevicePollerLinks (id int NOT NULL AUTO_INCREMENT, pollerBTAddress varchar(50) NOT NULL,
                targetBTAddress varchar(50) NOT NULL, lastSuccessTime datetime, lastFailureTime datetime,
                updateTime datetime, createdTime datetime, PRIMARY KEY (id),
                UNIQUE INDEX idx_devicepollerlinks_poller_target (pollerBTAddress, targetBTAddress))";
        $stmt = $this->db->query($sql);

        $res = new CommandResponse();
        $res->code = 0;
        $res->message = "Devices columns added";
        return $res;
    }

    public function QueryAll($sql, $values = []) {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function GetDevicesViewRows($headBTAddress = '', $competitionId = '', $sortSql = '', $limitSql = '', $visibleToUserId = null) {
        $cls = DeviceView::class;
        $sql = 'SELECT CASE WHEN Devices.reportTime > DATE_ADD(SYSDATE(), INTERVAL -6 MINUTE) THEN true ELSE false END recentlyReported,
        CASE WHEN Devices.connectedToInternetTime > DATE_ADD(SYSDATE(), INTERVAL -1 MINUTE) THEN true ELSE false END connectedToInternet,
        Devices.*, Competitions.name as competitionName, Controls.controlNumber as controlNumber, Controls.name as controlName, Controls.controlType as controlType, IFNULL(DeviceStatuses.batteryLevel, 0) as batteryLevel, IFNULL(DeviceStatuses.createdTime, "1980-01-01T00:00:08.000Z") as batteryLevelTime
        FROM Devices LEFT JOIN Competitions ON Devices.competitionId = Competitions.id
        LEFT JOIN Controls ON Devices.controlId = Controls.id
        LEFT JOIN DeviceStatuses ON (DeviceStatuses.Id = (SELECT Id FROM DeviceStatuses WHERE BTAddress = Devices.BTAddress ORDER BY createdTime DESC LIMIT 1))';

        $sqlParam = [];
        $conditions = [];
        if (trim($headBTAddress) != '') {
            $conditions[] = 'Devices.headBTAddress = :headBTAddress';
            $sqlParam['headBTAddress'] = $headBTAddress;
        }
        if (trim($competitionId) != '') {
            $conditions[] = 'Devices.competitionId = :competitionId';
            $sqlParam['competitionId'] = $competitionId;
        }
        if ($visibleToUserId !== null) {
            // same rule as UserCanMonitorDevice: competition the user can view, or an explicit device grant
            $conditions[] = '(Devices.competitionId IN (SELECT c.id FROM Competitions c WHERE c.createdByUserId = :visUserId1
                    OR c.id IN (SELECT ca.competitionId FROM CompetitionAccesses ca WHERE ca.UserId = :visUserId2))
                OR Devices.BTAddress IN (SELECT da.BTAddress FROM DeviceAccesses da WHERE da.UserId = :visUserId3))';
            $sqlParam['visUserId1'] = $visibleToUserId;
            $sqlParam['visUserId2'] = $visibleToUserId;
            $sqlParam['visUserId3'] = $visibleToUserId;
        }
        if ($conditions) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= $sortSql . ' ' . $limitSql;

        return $this->GetAllBySql($cls, $sql, $sqlParam);
    }

    /**
     * Raw root-uploaded snapshot, every allocated address included (ghost/unresolved ones too) - unlike
     * BuildCompetitionMeshTopology, which filters down to drawable/resolved devices only. Same snapshot
     * selection (freshest root upload for the competition) as that method, just no filtering of the rows.
     */
    public function GetRawMeshSnapshot($competitionId) {
        $mtCls = MeshTopology::class;
        $snapshotSql = "SELECT m.* FROM {$mtCls::$tableName} m JOIN Devices d ON d.BTAddress = m.BTAddress
            WHERE d.competitionId = :competitionId AND m.isRoot = 1
              AND m.updateTime > DATE_ADD(SYSDATE(), INTERVAL -10 MINUTE)
            ORDER BY m.snapshotTime DESC LIMIT 1";
        $snapshot = $this->GetBySql($mtCls, $snapshotSql, ['competitionId' => $competitionId]);
        if (!$snapshot) return null;
        $nodes = json_decode($snapshot->nodes, true);
        return [
            'rootBTAddress' => $snapshot->BTAddress,
            'snapshotTime' => (int)$snapshot->snapshotTime,
            'updateTime' => $snapshot->updateTime,
            'nodes' => is_array($nodes) ? $nodes : [],
        ];
    }

    /**
     * Every device's own latest topology submission (root or not), keyed by BTAddress - for showing a
     * node's own partial/local view in its own popup only. Deliberately NOT used to build links/nodes
     * for the map (that stays root-only, see BuildCompetitionMeshTopology) - a non-root submission can be
     * a smaller, staler subset (its own row plus whatever its relays carried), not the authoritative tree.
     */
    public function GetAllRawMeshSnapshotsForCompetition($competitionId) {
        $mtCls = MeshTopology::class;
        $sql = "SELECT m.* FROM {$mtCls::$tableName} m JOIN Devices d ON d.BTAddress = m.BTAddress
            WHERE d.competitionId = :competitionId
              AND m.updateTime > DATE_ADD(SYSDATE(), INTERVAL -10 MINUTE)";
        $rows = $this->GetAllBySql($mtCls, $sql, ['competitionId' => $competitionId]);
        $result = [];
        foreach ($rows as $row) {
            $nodes = json_decode($row->nodes, true);
            $result[$row->BTAddress] = [
                'updateTime' => $row->updateTime,
                'isRoot' => (bool)$row->isRoot,
                'nodes' => is_array($nodes) ? $nodes : [],
            ];
        }
        return $result;
    }

    public function BuildCompetitionMeshTopology($competitionId) {
        $deviceSql = "SELECT Devices.BTAddress, Devices.name, Devices.controlId,
            UPPER(REPLACE(Devices.BTAddress, ':', '')) AS deviceId,
            Controls.controlNumber, Controls.controlType, Controls.mapX, Controls.mapY,
            CASE WHEN Devices.reportTime > DATE_ADD(SYSDATE(), INTERVAL -6 MINUTE) THEN true ELSE false END recentlyReported,
            CASE WHEN Devices.connectedToInternetTime > DATE_ADD(SYSDATE(), INTERVAL -1 MINUTE) THEN true ELSE false END connectedToInternet
        FROM Devices LEFT JOIN Controls ON Devices.controlId = Controls.id
        WHERE Devices.competitionId = :competitionId";
        $devices = $this->GetAllBySql(MeshTopologyNode::class, $deviceSql, ['competitionId' => $competitionId]);

        $deviceByDeviceId = [];
        $deviceByBTAddress = [];
        foreach ($devices as $device) {
            $deviceByDeviceId[strtoupper($device->deviceId)] = $device;
            $deviceByBTAddress[$device->BTAddress] = $device;
        }

        $stateSql = "SELECT ms.* FROM MeshStates ms JOIN Devices d ON d.BTAddress = ms.BTAddress
        WHERE d.competitionId = :competitionId
          AND ms.updateTime > DATE_ADD(SYSDATE(), INTERVAL -10 MINUTE)";
        $states = $this->GetAllBySql(MeshState::class, $stateSql, ['competitionId' => $competitionId]);
        $stateByBTAddress = [];
        foreach ($states as $state) {
            $stateByBTAddress[$state->BTAddress] = $state;
        }

        // Root-only uploads: the newest fresh root snapshot is the tree.
        $mtCls = MeshTopology::class;
        $snapshotSql = "SELECT m.* FROM {$mtCls::$tableName} m JOIN Devices d ON d.BTAddress = m.BTAddress
        WHERE d.competitionId = :competitionId AND m.isRoot = 1
          AND m.updateTime > DATE_ADD(SYSDATE(), INTERVAL -10 MINUTE)
        ORDER BY m.snapshotTime DESC LIMIT 1";
        $snapshot = $this->GetBySql($mtCls, $snapshotSql, ['competitionId' => $competitionId]);

        $isDrawable = function ($device) {
            return $device !== null && $device->mapX !== null && $device->mapY !== null;
        };

        $res = ['updatedTime' => null, 'health' => null, 'nodes' => [], 'links' => []];
        $snapshotNodes = [];
        $addrToDeviceId = [];
        if ($snapshot) {
            $snapshotNodes = json_decode($snapshot->nodes, true);
            if (!is_array($snapshotNodes)) $snapshotNodes = [];
            foreach ($snapshotNodes as $node) {
                $addrToDeviceId[(int)$node['addr']] = strtoupper($node['deviceId']);
            }
            $res['updatedTime'] = (int)$snapshot->snapshotTime;
            // Same snapshot row the rest of this method uses - handing it back avoids a second,
            // separately-timed "latest root snapshot" query (GetRawMeshSnapshot) racing a new upload
            // and showing costs that don't match the links built below.
            $res['rawNodes'] = $snapshotNodes;
            $res['rawUpdateTime'] = $snapshot->updateTime;
        }

        $nodes = [];
        $drawableDeviceIds = [];
        $representedBTAddress = [];
        foreach ($snapshotNodes as $node) {
            $deviceId = strtoupper($node['deviceId']);
            $device = $deviceByDeviceId[$deviceId] ?? null;
            if (!$isDrawable($device)) continue;

            $parentDeviceId = null;
            $parentAddr = (int)($node['parent'] ?? 0);
            if ($parentAddr > 0 && isset($addrToDeviceId[$parentAddr]) && $addrToDeviceId[$parentAddr] !== $deviceId) {
                $parentDeviceId = $addrToDeviceId[$parentAddr];
            }
            $parentDevice = $parentDeviceId !== null ? ($deviceByDeviceId[$parentDeviceId] ?? null) : null;

            $state = $stateByBTAddress[$device->BTAddress] ?? null;
            $topologyHopCount = isset($node['hopCount']) ? (int)$node['hopCount'] : null;

            // Direct MeshState parent (the device's own heartbeat report), separate from parentBTAddress
            // above (the root's topology-blob view) - the two can disagree, see parentBTAddress's own lag.
            $directParentBTAddress = null;
            if ($state && $state->parentAddr !== null) {
                $directParentAddr = (int)$state->parentAddr;
                if ($directParentAddr > 0 && isset($addrToDeviceId[$directParentAddr]) && $addrToDeviceId[$directParentAddr] !== $deviceId) {
                    $directParentDevice = $deviceByDeviceId[$addrToDeviceId[$directParentAddr]] ?? null;
                    if ($isDrawable($directParentDevice)) $directParentBTAddress = $directParentDevice->BTAddress;
                }
            }

            $nodes[] = [
                'BTAddress' => $device->BTAddress,
                'deviceId' => $deviceId,
                'addr' => (int)$node['addr'],
                'isRoot' => $device->BTAddress === $snapshot->BTAddress,
                'parentBTAddress' => $isDrawable($parentDevice) ? $parentDevice->BTAddress : null,
                'directParentBTAddress' => $directParentBTAddress,
                'directDeviceId' => $state ? $state->deviceId : null,
                'directUpdateTime' => $state ? $state->updateTime : null,
                'hopCount' => $state && $state->hopCount !== null ? (int)$state->hopCount : $topologyHopCount,
                'state' => $state ? (int)$state->state : null,
                'pathCost' => $state && $state->pathCost !== null ? (int)$state->pathCost : null,
                'transmitQueue' => $state && $state->transmitQueue !== null ? (int)$state->transmitQueue : null,
                'txOk' => $state && $state->txOk !== null ? (int)$state->txOk : null,
                'txBusy' => $state && $state->txBusy !== null ? (int)$state->txBusy : null,
                'standby' => $state ? (bool)$state->standby : false,
                'unknownType' => $state && $state->unknownType !== null ? (int)$state->unknownType : null,
                'unknownDeviceId' => $state ? $state->unknownDeviceId : null,
                'unknownLastHop' => $state && $state->unknownLastHop !== null ? (int)$state->unknownLastHop : null,
                'unknownRssi' => $state && $state->unknownRssi !== null ? (int)$state->unknownRssi : null,
                'unknownSnr' => $state && $state->unknownSnr !== null ? (int)$state->unknownSnr : null,
                'unknownAgeMs' => $state && $state->unknownAgeMs !== null ? (int)$state->unknownAgeMs : null,
                'txHost' => $state && $state->txHost !== null ? (int)$state->txHost : null,
                'rxDownlink' => $state && $state->rxDownlink !== null ? (int)$state->rxDownlink : null,
                'unknownSrc' => $state && $state->unknownSrc !== null ? (int)$state->unknownSrc : null,
                'unknownPlen' => $state && $state->unknownPlen !== null ? (int)$state->unknownPlen : null,
                'neighbourCount' => $state && $state->neighbourCount !== null ? (int)$state->neighbourCount : null,
                'epoch' => $state && $state->epoch !== null ? (int)$state->epoch : null,
                'allocVersion' => $state && $state->allocVersion !== null ? (int)$state->allocVersion : null,
                'allocatedAddresses' => $state && $state->allocatedAddresses !== null ? (int)$state->allocatedAddresses : null,
                'overheadPercent' => $state && $state->overheadPercent !== null ? (float)$state->overheadPercent : null,
                'ackTimeoutMs' => $state && $state->ackTimeoutMs !== null ? (int)$state->ackTimeoutMs : null,
                'demodFloorX10' => $state && $state->demodFloorX10 !== null ? (int)$state->demodFloorX10 : null,
                'parentSnrX10' => $state && $state->parentSnrX10 !== null ? (int)$state->parentSnrX10 : null,
                'snapshotTime' => (int)$snapshot->snapshotTime,
                'controlId' => $device->controlId,
                'controlNumber' => $device->controlNumber,
                'controlType' => $device->controlType,
                'mapX' => $device->mapX,
                'mapY' => $device->mapY,
                'deviceName' => $device->name,
                'recentlyReported' => (bool)$device->recentlyReported,
                'connectedToInternet' => (bool)$device->connectedToInternet,
            ];
            $drawableDeviceIds[$deviceId] = true;
            $representedBTAddress[$device->BTAddress] = true;
        }

        // Neighbour links: resolve snapshot-local addr -> deviceId, keep only links whose both ends
        // are drawable, dedupe A-B/B-A. Each end's own reported cost is kept separately
        // (costFrom/costTo) so both directions can be shown; `cost` stays the min for colouring.
        $links = [];
        foreach ($snapshotNodes as $node) {
            $fromDeviceId = strtoupper($node['deviceId']);
            if (!isset($drawableDeviceIds[$fromDeviceId])) continue;
            if (empty($node['neighbours']) || !is_array($node['neighbours'])) continue;
            foreach ($node['neighbours'] as $neighbour) {
                if (!isset($neighbour['addr'])) continue;
                $toDeviceId = $addrToDeviceId[(int)$neighbour['addr']] ?? null;
                if ($toDeviceId === null || $toDeviceId === $fromDeviceId) continue;
                if (!isset($drawableDeviceIds[$toDeviceId])) continue;
                $key = $fromDeviceId < $toDeviceId ? "$fromDeviceId|$toDeviceId" : "$toDeviceId|$fromDeviceId";
                $cost = isset($neighbour['cost']) ? (int)$neighbour['cost'] : null;
                $rawCost = isset($neighbour['rawCost']) ? (int)$neighbour['rawCost'] : null;
                if (!isset($links[$key])) {
                    $fromBT = $deviceByDeviceId[$fromDeviceId]->BTAddress;
                    $toBT = $deviceByDeviceId[$toDeviceId]->BTAddress;
                    $links[$key] = $fromDeviceId < $toDeviceId
                        ? ['fromBTAddress' => $fromBT, 'toBTAddress' => $toBT]
                        : ['fromBTAddress' => $toBT, 'toBTAddress' => $fromBT];
                    $links[$key]['cost'] = null;
                    $links[$key]['costFrom'] = null;
                    $links[$key]['costTo'] = null;
                    $links[$key]['rawCostFrom'] = null;
                    $links[$key]['rawCostTo'] = null;
                }
                // $fromDeviceId reports $cost to reach $toDeviceId; file it on that end.
                if ($deviceByDeviceId[$fromDeviceId]->BTAddress === $links[$key]['fromBTAddress']) {
                    $links[$key]['costFrom'] = $cost;
                    $links[$key]['rawCostFrom'] = $rawCost;
                } else {
                    $links[$key]['costTo'] = $cost;
                    $links[$key]['rawCostTo'] = $rawCost;
                }
                if ($cost !== null && ($links[$key]['cost'] === null || $cost < $links[$key]['cost'])) {
                    $links[$key]['cost'] = $cost;
                }
            }
        }

        // parentBTAddress (from each node's own `parent` field) and the neighbour-cost table (from its
        // `neighbours` field) are populated independently by firmware, on different timing, before the
        // whole tree gets rolled up and uploaded by the root in one shot - so a node can already have a
        // resolved parent while its (or the parent's) neighbour-cost entry for that pair hasn't landed in
        // this particular snapshot yet. Without this, that pair would show "parent: X" in text but draw no
        // line until a later snapshot catches up. Ensure every resolved parent relationship is drawable,
        // cost=null meaning "known parent, cost not yet reported" rather than "no link".
        $deviceIdByBTAddress = [];
        foreach ($deviceByDeviceId as $did => $dev) { $deviceIdByBTAddress[$dev->BTAddress] = $did; }
        foreach ($nodes as $node) {
            if ($node['parentBTAddress'] === null) continue;
            $toDeviceId = $deviceIdByBTAddress[$node['parentBTAddress']] ?? null;
            if ($toDeviceId === null) continue;
            $fromDeviceId = $node['deviceId'];
            $key = $fromDeviceId < $toDeviceId ? "$fromDeviceId|$toDeviceId" : "$toDeviceId|$fromDeviceId";
            if (!isset($links[$key])) {
                $links[$key] = [
                    'fromBTAddress' => $node['BTAddress'],
                    'toBTAddress' => $node['parentBTAddress'],
                    'cost' => null,
                ];
            }
        }

        $rootState = $snapshot ? ($stateByBTAddress[$snapshot->BTAddress] ?? null) : null;
        if ($rootState) {
            $res['health'] = [
                'epoch' => $rootState->epoch !== null ? (int)$rootState->epoch : null,
                'allocVersion' => $rootState->allocVersion !== null ? (int)$rootState->allocVersion : null,
                'allocatedAddresses' => $rootState->allocatedAddresses !== null ? (int)$rootState->allocatedAddresses : null,
                'overheadPercent' => $rootState->overheadPercent !== null ? (float)$rootState->overheadPercent : null,
                'ackTimeoutMs' => $rootState->ackTimeoutMs !== null ? (int)$rootState->ackTimeoutMs : null,
                'snapshotTime' => (int)$rootState->snapshotTime,
            ];
        }

        // Self-nodes: a device with a fresh MeshState row that the root's tree doesn't cover (address
        // conflict, stale epoch, or no root snapshot at all) still gets a node built from its OWN report,
        // so its marker popup shows its self-reported mesh state + topology instead of going blank.
        foreach ($states as $state) {
            if (isset($representedBTAddress[$state->BTAddress])) continue;
            $device = $deviceByBTAddress[$state->BTAddress] ?? null;
            if (!$isDrawable($device)) continue;

            $selfDeviceId = $state->deviceId !== null ? $state->deviceId : strtoupper($device->deviceId);
            $parentBTAddress = null;
            if ($state->parentAddr !== null) {
                $parentAddr = (int)$state->parentAddr;
                if ($parentAddr > 0 && isset($addrToDeviceId[$parentAddr]) && $addrToDeviceId[$parentAddr] !== $selfDeviceId) {
                    $parentDevice = $deviceByDeviceId[$addrToDeviceId[$parentAddr]] ?? null;
                    if ($isDrawable($parentDevice)) $parentBTAddress = $parentDevice->BTAddress;
                }
            }

            $nodes[] = [
                'BTAddress' => $device->BTAddress,
                'deviceId' => $selfDeviceId,
                'addr' => $state->addr !== null ? (int)$state->addr : null,
                'isRoot' => (bool)$state->isRoot,
                'parentBTAddress' => $parentBTAddress,
                'directParentBTAddress' => $parentBTAddress,
                'directDeviceId' => $state->deviceId,
                'directUpdateTime' => $state->updateTime,
                'hopCount' => $state->hopCount !== null ? (int)$state->hopCount : null,
                'state' => $state->state !== null ? (int)$state->state : null,
                'pathCost' => $state->pathCost !== null ? (int)$state->pathCost : null,
                'transmitQueue' => $state->transmitQueue !== null ? (int)$state->transmitQueue : null,
                'txOk' => $state->txOk !== null ? (int)$state->txOk : null,
                'txBusy' => $state->txBusy !== null ? (int)$state->txBusy : null,
                'standby' => (bool)$state->standby,
                'unknownType' => $state->unknownType !== null ? (int)$state->unknownType : null,
                'unknownDeviceId' => $state->unknownDeviceId,
                'unknownLastHop' => $state->unknownLastHop !== null ? (int)$state->unknownLastHop : null,
                'unknownRssi' => $state->unknownRssi !== null ? (int)$state->unknownRssi : null,
                'unknownSnr' => $state->unknownSnr !== null ? (int)$state->unknownSnr : null,
                'unknownAgeMs' => $state->unknownAgeMs !== null ? (int)$state->unknownAgeMs : null,
                'txHost' => $state->txHost !== null ? (int)$state->txHost : null,
                'rxDownlink' => $state->rxDownlink !== null ? (int)$state->rxDownlink : null,
                'unknownSrc' => $state->unknownSrc !== null ? (int)$state->unknownSrc : null,
                'unknownPlen' => $state->unknownPlen !== null ? (int)$state->unknownPlen : null,
                'neighbourCount' => $state->neighbourCount !== null ? (int)$state->neighbourCount : null,
                'epoch' => $state->epoch !== null ? (int)$state->epoch : null,
                'allocVersion' => $state->allocVersion !== null ? (int)$state->allocVersion : null,
                'allocatedAddresses' => $state->allocatedAddresses !== null ? (int)$state->allocatedAddresses : null,
                'overheadPercent' => $state->overheadPercent !== null ? (float)$state->overheadPercent : null,
                'ackTimeoutMs' => $state->ackTimeoutMs !== null ? (int)$state->ackTimeoutMs : null,
                'snapshotTime' => $state->snapshotTime !== null ? (int)$state->snapshotTime : null,
                'controlId' => $device->controlId,
                'controlNumber' => $device->controlNumber,
                'controlType' => $device->controlType,
                'mapX' => $device->mapX,
                'mapY' => $device->mapY,
                'deviceName' => $device->name,
                'recentlyReported' => (bool)$device->recentlyReported,
                'connectedToInternet' => (bool)$device->connectedToInternet,
            ];
        }

        usort($nodes, function ($a, $b) {
            $ah = $a['hopCount'] === null ? PHP_INT_MAX : $a['hopCount'];
            $bh = $b['hopCount'] === null ? PHP_INT_MAX : $b['hopCount'];
            if ($ah !== $bh) return $ah <=> $bh;
            return strcmp($a['BTAddress'], $b['BTAddress']);
        });

        // Address-conflict detection: two live devices claiming the same mesh addr (e.g. one stuck on a
        // stale allocation while the root handed that addr to someone else). Positive addrs only - 0/null
        // is "unassigned" and legitimately shared.
        $addrGroups = [];
        foreach ($nodes as $node) {
            if ($node['addr'] === null || $node['addr'] <= 0) continue;
            $addrGroups[$node['addr']][] = $node;
        }
        $res['conflicts'] = [];
        foreach ($addrGroups as $addr => $group) {
            if (count($group) < 2) continue;
            $res['conflicts'][] = [
                'addr' => $addr,
                'devices' => array_map(function ($n) {
                    return ['BTAddress' => $n['BTAddress'], 'deviceId' => $n['deviceId'], 'deviceName' => $n['deviceName']];
                }, $group),
            ];
        }

        $res['nodes'] = $nodes;
        $res['links'] = array_values($links);
        return $res;
    }

    /**
     * Competition access rules without $_SESSION / PSR-7, so the MCP endpoint can apply the same rules.
     * Admins and creators always pass; others need a CompetitionAccesses row.
     */
    public function UserHasCompetitionAccess($userId, $isAdmin, $competitionId, $requireEdit = false) {
        if ($isAdmin) return true;
        $compCls = Competition::class;
        $competition = $this->Get($compCls, $compCls::$tableName, $competitionId);
        if (!$competition) return false;
        if ($competition->createdByUserId == $userId) return true;
        try {
            $compAccessCls = CompetitionAccess::class;
            $sql = "SELECT accessRole FROM {$compAccessCls::$tableName} WHERE competitionId = :competitionId AND UserId = :UserId";
            if ($requireEdit) $sql .= " AND accessRole = 'edit'";
            return $this->GetBySql($compAccessCls, $sql, ['competitionId' => $competitionId, 'UserId' => $userId]) !== null;
        } catch (\PDOException $e) {
            return false;
        }
    }

    /**
     * Competitions the user may see, with the user's accessRole ('edit' for admins and creators).
     */
    public function GetCompetitionsForUser($userId, $isAdmin) {
        $comps = $this->QueryAll("SELECT id, name, createdTime, createdByUserId FROM Competitions ORDER BY id LIMIT 200");
        if ($isAdmin) {
            foreach ($comps as &$c) { $c['accessRole'] = 'edit'; }
            unset($c);
            return $comps;
        }
        $grants = [];
        foreach ($this->QueryAll("SELECT competitionId, accessRole FROM CompetitionAccesses WHERE UserId = :userId", ['userId' => $userId]) as $grant) {
            $grants[(int)$grant['competitionId']] = $grant['accessRole'];
        }
        $visible = [];
        foreach ($comps as $c) {
            if ($c['createdByUserId'] == $userId) {
                $c['accessRole'] = 'edit';
            } elseif (isset($grants[(int)$c['id']])) {
                $c['accessRole'] = $grants[(int)$c['id']];
            } else {
                continue;
            }
            $visible[] = $c;
        }
        return $visible;
    }

    /**
     * Device monitoring rule without $_SESSION: device in a competition the user can view,
     * or an explicit DeviceAccesses grant. Mirrors the filter in GetDevicesViewRows.
     */
    public function UserCanMonitorDevice($userId, $BTAddress) {
        $sql = "SELECT 1 FROM Devices d WHERE d.BTAddress = :BTAddress AND (
                d.competitionId IN (SELECT c.id FROM Competitions c WHERE c.createdByUserId = :userId1
                    OR c.id IN (SELECT ca.competitionId FROM CompetitionAccesses ca WHERE ca.UserId = :userId2))
                OR d.BTAddress IN (SELECT da.BTAddress FROM DeviceAccesses da WHERE da.UserId = :userId3)) LIMIT 1";
        return $this->QueryAll($sql, ['BTAddress' => $BTAddress, 'userId1' => $userId, 'userId2' => $userId, 'userId3' => $userId]) !== [];
    }

    /**
     * Check if a user has an explicit DeviceAccesses grant for a device - deliberately narrower than
     * UserCanMonitorDevice (which also allows access via competition ownership) and never bypassed for
     * admins. Used where "granted this specific device" must mean exactly that, nothing broader.
     */
    public function UserHasExplicitDeviceGrant($userId, $BTAddress) {
        return $this->QueryAll(
            "SELECT 1 FROM DeviceAccesses WHERE BTAddress = :BTAddress AND UserId = :userId LIMIT 1",
            ['BTAddress' => $BTAddress, 'userId' => $userId]
        ) !== [];
    }

    public function CreateCompetition($name, $createdByUserId) {
        $this->RunSql("INSERT INTO Competitions (name, createdByUserId, updateTime, createdTime) VALUES (:name, :createdByUserId, NOW(), NOW())",
            ['name' => $name, 'createdByUserId' => $createdByUserId]);
        return (int)$this->db->lastInsertId();
    }

    public function RenameCompetition($competitionId, $name) {
        $this->RunSql("UPDATE Competitions SET name = :name, updateTime = NOW() WHERE id = :id", ['name' => $name, 'id' => $competitionId]);
    }

    /**
     * Same uniqueness rule as the web's postControl: controlNumber must be unique within the competition
     * for that controlType.
     */
    public function CreateControl($competitionId, $controlNumber, $name, $description, $controlType) {
        if ($this->QueryAll("SELECT id FROM Controls WHERE competitionId = :competitionId AND controlType = :controlType AND controlNumber = :controlNumber",
            ['competitionId' => $competitionId, 'controlType' => $controlType, 'controlNumber' => $controlNumber])) {
            throw new InvalidArgumentException("Control number $controlNumber already exists in this competition");
        }
        $this->RunSql("INSERT INTO Controls (competitionId, controlNumber, name, description, controlType, updateTime, createdTime)
            VALUES (:competitionId, :controlNumber, :name, :description, :controlType, NOW(), NOW())",
            ['competitionId' => $competitionId, 'controlNumber' => $controlNumber, 'name' => $name, 'description' => $description, 'controlType' => $controlType]);
        return (int)$this->db->lastInsertId();
    }

    public function UpdateControl($controlId, $name, $description, $controlNumber) {
        $rows = $this->QueryAll("SELECT competitionId, controlType FROM Controls WHERE id = :id", ['id' => $controlId]);
        if (!$rows) throw new InvalidArgumentException("No control with id $controlId");

        if ($controlNumber !== null && $this->QueryAll(
            "SELECT id FROM Controls WHERE competitionId = :competitionId AND controlType = :controlType AND controlNumber = :controlNumber AND id != :id",
            ['competitionId' => $rows[0]['competitionId'], 'controlType' => $rows[0]['controlType'], 'controlNumber' => $controlNumber, 'id' => $controlId]
        )) {
            throw new InvalidArgumentException("Control number $controlNumber already exists in this competition");
        }

        $sets = [];
        $params = ['id' => $controlId];
        if ($name !== null) { $sets[] = 'name = :name'; $params['name'] = $name; }
        if ($description !== null) { $sets[] = 'description = :description'; $params['description'] = $description; }
        if ($controlNumber !== null) { $sets[] = 'controlNumber = :controlNumber'; $params['controlNumber'] = $controlNumber; }
        if (!$sets) return;
        $sets[] = 'updateTime = NOW()';
        $this->RunSql("UPDATE Controls SET " . implode(', ', $sets) . " WHERE id = :id", $params);
    }

    /**
     * Same as the web's deleteControl: a plain delete, no cleanup of Devices.controlId rows that pointed
     * at it (there's no FK there either) - pre-existing behavior, not something new introduced here.
     */
    public function DeleteControl($controlId) {
        if (!$this->QueryAll("SELECT id FROM Controls WHERE id = :id", ['id' => $controlId])) {
            throw new InvalidArgumentException("No control with id $controlId");
        }
        $this->RunSql("DELETE FROM Controls WHERE id = :id", ['id' => $controlId]);
    }

    /**
     * Same effect as the web's postDeviceSetCompetition: clears controlId when the competition actually
     * changes, since a control assignment from the old competition can't carry over to the new one.
     */
    public function AssignDeviceToCompetition($btAddress, $competitionId, $userId) {
        $deviceRows = $this->QueryAll("SELECT competitionId FROM Devices WHERE BTAddress = :btAddress", ['btAddress' => $btAddress]);
        if (!$deviceRows) throw new InvalidArgumentException("No device with BTAddress $btAddress");
        if (!$this->QueryAll("SELECT id FROM Competitions WHERE id = :id", ['id' => $competitionId])) {
            throw new InvalidArgumentException("No competition with id $competitionId");
        }

        $competitionChanged = $deviceRows[0]['competitionId'] != $competitionId;
        $sql = $competitionChanged
            ? "UPDATE Devices SET competitionId = :competitionId, competitionIdSetByUserId = :userId, controlId = NULL, updateTime = NOW() WHERE BTAddress = :btAddress"
            : "UPDATE Devices SET competitionId = :competitionId, competitionIdSetByUserId = :userId, updateTime = NOW() WHERE BTAddress = :btAddress";
        $this->RunSql($sql, ['competitionId' => $competitionId, 'userId' => $userId, 'btAddress' => $btAddress]);
    }

    public function UpdateDeviceDescription($btAddress, $description) {
        if (!$this->QueryAll("SELECT 1 FROM Devices WHERE BTAddress = :btAddress", ['btAddress' => $btAddress])) {
            throw new InvalidArgumentException("No device with BTAddress $btAddress");
        }
        $this->RunSql("UPDATE Devices SET description = :description, updateTime = NOW() WHERE BTAddress = :btAddress",
            ['description' => $description, 'btAddress' => $btAddress]);
    }

    /**
     * Delete a queued command outright - 'done' ones are left alone since there's a recorded result to
     * preserve; only pending/in_flight ones (no result yet) are removed by this.
     */
    public function CancelDeviceCommand($commandId) {
        $rows = $this->QueryAll("SELECT status FROM DeviceCommands WHERE id = :id", ['id' => $commandId]);
        if (!$rows) throw new InvalidArgumentException("No command with id $commandId");
        if ($rows[0]['status'] === 'done') {
            throw new InvalidArgumentException("Command $commandId is already done - nothing to cancel");
        }
        $this->RunSql("DELETE FROM DeviceCommands WHERE id = :id", ['id' => $commandId]);
    }

    /**
     * Same logic as the web's postDeviceSetControl: controlId directly (must belong to the device's own
     * competition), or controlType ('Repeater'/'Receiver') + controlNumber to find-or-create that control,
     * or neither to clear the assignment.
     */
    public function SetDeviceControl($btAddress, $controlId, $controlType, $controlNumber) {
        $cls = Device::class;
        $device = $this->GetBySql($cls, "SELECT * FROM {$cls::$tableName} WHERE BTAddress = :BTAddress", ['BTAddress' => $btAddress]);
        if (!$device) throw new InvalidArgumentException("No device with BTAddress $btAddress");

        if ($controlType !== null && !in_array($controlType, ['Repeater', 'Receiver'], true)) {
            throw new InvalidArgumentException("controlType must be 'Repeater' or 'Receiver'");
        }

        if ($controlType !== null && $controlNumber) {
            $controlCls = Control::class;
            $sql = "SELECT * FROM {$controlCls::$tableName} WHERE competitionId = :competitionId AND controlType = :controlType AND controlNumber = :controlNumber";
            $control = $this->GetBySql($controlCls, $sql, [
                'competitionId' => $device->competitionId,
                'controlType' => $controlType,
                'controlNumber' => $controlNumber
            ]);
            if ($control) {
                $controlId = $control->id;
            } else {
                try {
                    $insertData = [
                        'competitionId' => $device->competitionId,
                        'controlNumber' => $controlNumber,
                        'controlType' => $controlType,
                        'name' => $controlType . ' ' . $controlNumber
                    ];
                    $controlId = $this->Insert($controlCls, $insertData, $controlCls::$tableName);
                } catch (\PDOException $e) {
                    $control = $this->GetBySql($controlCls, $sql, [
                        'competitionId' => $device->competitionId,
                        'controlType' => $controlType,
                        'controlNumber' => $controlNumber
                    ]);
                    if ($control) $controlId = $control->id;
                }
            }
        }

        // Always re-validate, regardless of how controlId was set (passed directly, or just
        // found/created above) - closes the gap where a bogus controlType value used to skip this.
        if ($controlId !== null) {
            $controlCls = Control::class;
            $control = $this->Get($controlCls, $controlCls::$tableName, $controlId);
            if (!$control || $control->competitionId != $device->competitionId) {
                throw new InvalidArgumentException("Control does not belong to the device's competition");
            }
        }

        if ($controlId !== null) {
            $this->RunSql("UPDATE {$cls::$tableName} SET `controlId` = :controlId, `updateTime` = NOW() WHERE BTAddress = :BTAddress",
                ['BTAddress' => $btAddress, 'controlId' => $controlId]);
        } else {
            $this->RunSql("UPDATE {$cls::$tableName} SET `controlId` = NULL, `updateTime` = NOW() WHERE BTAddress = :BTAddress",
                ['BTAddress' => $btAddress]);
        }
    }

    /**
     * Device-reported catalog of callable local-API commands (set via AvailableCommands). Monitor never
     * hardcodes this list - it only relays whatever the device said, falling back to a sibling device's
     * catalog in the same competition if this one hasn't reported yet (devices in one competition are
     * assumed to run the same WiRoc-Python-2 version and expose the same commands).
     */
    /**
     * Weak corroboration against device impersonation under the shared api_key (BTAddress is a claim, not
     * a credential): if we've seen a fresh publicIPAddress for this BTAddress recently, a request claiming
     * to be it from a different public IP is suspicious. Does not stop a device on the same LAN impersonating
     * a sibling (inherent to the relay design, which requires LAN siblings to trust each other) - only
     * cross-network impersonation. Returns true (allow) whenever there's nothing fresh to compare against.
     */
    public function CheckDeviceIpCorroboration($btAddress, $remoteAddr) {
        if ($remoteAddr === null) return true;
        $rows = $this->QueryAll("SELECT publicIPAddress, TIMESTAMPDIFF(SECOND, ipAddressTime, NOW()) ipAge FROM Devices WHERE BTAddress = :btAddress", ['btAddress' => $btAddress]);
        if (!$rows || $rows[0]['publicIPAddress'] === null || $rows[0]['ipAge'] === null || (int)$rows[0]['ipAge'] > 600) return true;
        return $rows[0]['publicIPAddress'] === $remoteAddr;
    }

    public function GetCommandCatalog($btAddress) {
        $rows = $this->QueryAll("SELECT availableCommands FROM Devices WHERE BTAddress = :btAddress AND availableCommands IS NOT NULL", ['btAddress' => $btAddress]);
        if ($rows) return json_decode($rows[0]['availableCommands'], true);

        $deviceRows = $this->QueryAll("SELECT competitionId FROM Devices WHERE BTAddress = :btAddress", ['btAddress' => $btAddress]);
        $competitionId = $deviceRows ? $deviceRows[0]['competitionId'] : null;
        if ($competitionId === null) return null;

        $fallback = $this->QueryAll("SELECT availableCommands FROM Devices WHERE competitionId = :competitionId AND availableCommands IS NOT NULL
            ORDER BY availableCommandsTime DESC LIMIT 1", ['competitionId' => $competitionId]);
        return $fallback ? json_decode($fallback[0]['availableCommands'], true) : null;
    }

    /**
     * Queue a command for a device. command_name is validated against GetCommandCatalog - this is what makes
     * it an allow-list instead of a raw-path passthrough. path/isIdempotent are copied from the catalog entry
     * at queue time so a device changing its reported catalog later can't change an already-queued command's behavior.
     */
    public function QueueDeviceCommand($targetBTAddress, $commandName, $params, $createdByUserId) {
        $deviceRows = $this->QueryAll("SELECT competitionId FROM Devices WHERE BTAddress = :btAddress", ['btAddress' => $targetBTAddress]);
        if (!$deviceRows) throw new InvalidArgumentException("No device with BTAddress $targetBTAddress");

        $catalog = $this->GetCommandCatalog($targetBTAddress);
        $commands = is_array($catalog) ? ($catalog['commands'] ?? $catalog) : [];
        $entry = null;
        foreach ($commands as $c) {
            if (($c['name'] ?? null) === $commandName) { $entry = $c; break; }
        }
        if ($entry === null) throw new InvalidArgumentException("Unknown command '$commandName' for device $targetBTAddress");

        $isIdempotent = empty($entry['idempotent']) ? 0 : 1;
        if (self::looksDestructive($entry['path'] ?? '', $commandName)) $isIdempotent = 0;

        $this->RunSql("INSERT INTO DeviceCommands (competitionId, targetBTAddress, commandName, path, isIdempotent, params, status, createdByUserId, updateTime, createdTime)
            VALUES (:competitionId, :targetBTAddress, :commandName, :path, :isIdempotent, :params, 'pending', :createdByUserId, NOW(), NOW())", [
            'competitionId' => $deviceRows[0]['competitionId'],
            'targetBTAddress' => $targetBTAddress,
            'commandName' => $commandName,
            'path' => $entry['path'] ?? '',
            'isIdempotent' => $isIdempotent,
            'params' => $params === null ? null : json_encode($params),
            'createdByUserId' => $createdByUserId,
        ]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Safety floor, not an allow-list: regardless of what a device's self-reported catalog claims, never
     * trust "idempotent" for a command that looks destructive by name - closes the case where a poisoned
     * catalog marks e.g. restart/shutdown as safe-to-retry, which would otherwise double-fire it.
     */
    private static function looksDestructive($path, $commandName) {
        $haystack = strtolower($path . ' ' . $commandName);
        foreach (['restart', 'shutdown', 'delete', 'drop', 'wipe', 'format', 'factoryreset'] as $pattern) {
            if (strpos($haystack, $pattern) !== false) return true;
        }
        return false;
    }

    /**
     * Drop DeviceCommands rows older than 15 minutes regardless of status - pending/in_flight ones that
     * never got picked up or never got a result, and done ones that already have. No scheduled job exists
     * on this host, so this piggybacks on PendingCommands traffic (already frequent while anyone is
     * long-polling); a competition with nobody currently polling won't get swept until polling resumes.
     * ponytail: opportunistic sweep tied to poll traffic, add a real cron/webcron hit if that gap matters.
     */
    public function CleanupOldDeviceCommands() {
        $this->RunSql("DELETE FROM DeviceCommands WHERE createdTime < NOW() - INTERVAL 15 MINUTE", []);
    }

    /**
     * Commands for a poller to execute, long-polled from PendingCommands. Direct: commands addressed to
     * $btAddress itself. Relay: pending commands for siblings in the same competition that are NOT themselves
     * currently polling (stale lastPollTime) - first-poller-to-ask wins (guarded by the conditional UPDATE so
     * a command can't be handed to two pollers at once).
     */
    /**
     * ponytail: temporary read-only diagnostic for the relay-eligibility bug - runs the exact relay
     * candidate SELECT from GetPendingCommandsForPoller with no claiming/side effects, plus the raw
     * inputs, so the mismatch can be seen directly instead of guessed at. Remove once root-caused.
     */
    public function DebugRelayEligibility($btAddress) {
        $deviceRows = $this->QueryAll("SELECT competitionId, lastPollTime, localIPAddress FROM Devices WHERE BTAddress = :btAddress", ['btAddress' => $btAddress]);
        if (!$deviceRows) return ['error' => "No device with BTAddress $btAddress"];
        $competitionId = $deviceRows[0]['competitionId'];
        $pollerLocalIP = $deviceRows[0]['localIPAddress'];

        $nowRow = $this->QueryAll("SELECT NOW() now");

        $pendingForCompetition = $this->QueryAll(
            "SELECT id, targetBTAddress, status, competitionId FROM DeviceCommands WHERE competitionId = :competitionId",
            ['competitionId' => $competitionId]
        );

        $relayCandidates = $this->QueryAll("SELECT dc.id, dc.targetBTAddress, dc.status, d.lastPollTime targetLastPollTime,
                TIMESTAMPDIFF(SECOND, d.lastPollTime, NOW()) targetPollAgeSeconds,
                d.localIPAddress targetLocalIPAddress,
                SUBSTRING_INDEX(d.localIPAddress, '.', 2) targetIpPrefix,
                SUBSTRING_INDEX(:pollerLocalIP, '.', 2) pollerIpPrefix
            FROM DeviceCommands dc
            JOIN Devices d ON d.BTAddress = dc.targetBTAddress
            WHERE dc.status = 'pending' AND dc.competitionId = :competitionId
                AND dc.targetBTAddress != :btAddress
                AND (d.lastPollTime IS NULL OR d.lastPollTime < NOW() - INTERVAL 1 MINUTE)
                AND SUBSTRING_INDEX(d.localIPAddress, '.', 2) = SUBSTRING_INDEX(:pollerLocalIP2, '.', 2)",
            ['competitionId' => $competitionId, 'btAddress' => $btAddress, 'pollerLocalIP' => $pollerLocalIP, 'pollerLocalIP2' => $pollerLocalIP]);

        return [
            'pollerLocalIPAddress' => $pollerLocalIP,
            'pollerBTAddress' => $btAddress,
            'pollerCompetitionId' => $competitionId,
            'pollerCompetitionIdType' => gettype($competitionId),
            'now' => $nowRow ? $nowRow[0]['now'] : null,
            'allPendingOrOtherStatusInCompetition' => $pendingForCompetition,
            'relayCandidatesFound' => $relayCandidates,
        ];
    }

    public function GetPendingCommandsForPoller($btAddress) {
        $this->RunSql("UPDATE Devices SET lastPollTime = NOW() WHERE BTAddress = :btAddress", ['btAddress' => $btAddress]);

        $deviceRows = $this->QueryAll("SELECT competitionId, localIPAddress FROM Devices WHERE BTAddress = :btAddress", ['btAddress' => $btAddress]);
        if (!$deviceRows) return [];
        $competitionId = $deviceRows[0]['competitionId'];
        $pollerLocalIP = $deviceRows[0]['localIPAddress'];

        $commands = [];

        $direct = $this->QueryAll("SELECT id, targetBTAddress, path, params FROM DeviceCommands
            WHERE targetBTAddress = :btAddress AND status = 'pending'", ['btAddress' => $btAddress]);
        foreach ($direct as $c) {
            $stmt = $this->db->prepare("UPDATE DeviceCommands SET status = 'in_flight', pollerBTAddress = :poller, deliveredTime = NOW(), updateTime = NOW()
                WHERE id = :id AND status = 'pending'");
            $stmt->execute(['poller' => $btAddress, 'id' => $c['id']]);
            if ($stmt->rowCount() === 0) continue;
            $commands[] = [
                'commandId' => (int)$c['id'],
                'targetBtAddress' => $c['targetBTAddress'],
                'targetLocalIPAddress' => null,
                'path' => $c['path'],
                'params' => $c['params'] === null ? null : json_decode($c['params'], true),
            ];
        }

        if ($competitionId !== null) {
            // ponytail: no longer prefers a past-successful DevicePollerLinks pairing - that preference was
            // implemented as a hard exclusion (one historical link row per poller, so any poller other than
            // an exact past match got skipped forever, even when nobody else was ever going to ask). In the
            // real deployment (one elected poller per LAN) that contention barely exists, so first-currently-
            // polling-device-to-ask is simpler and doesn't risk starving a command. DevicePollerLinks is still
            // written for diagnostics, just not read here.
            // Same-LAN heuristic: only relay to a target whose local IP shares the poller's first two octets
            // (e.g. 192.168.x.x) - a poller on a different network can never reach the target's local IP
            // anyway, so this keeps it from grabbing (and failing) a command meant for that other network's
            // own poller. A null localIPAddress on either side can't match (SQL NULL semantics), so a poller
            // with no recorded local IP yet simply isn't eligible to relay until it has one.
            $relayCandidates = $this->QueryAll("SELECT dc.id, dc.targetBTAddress, dc.path, dc.params, d.localIPAddress
                FROM DeviceCommands dc
                JOIN Devices d ON d.BTAddress = dc.targetBTAddress
                WHERE dc.status = 'pending' AND dc.competitionId = :competitionId
                    AND dc.targetBTAddress != :btAddress
                    AND (d.lastPollTime IS NULL OR d.lastPollTime < NOW() - INTERVAL 1 MINUTE)
                    AND SUBSTRING_INDEX(d.localIPAddress, '.', 2) = SUBSTRING_INDEX(:pollerLocalIP, '.', 2)",
                ['competitionId' => $competitionId, 'btAddress' => $btAddress, 'pollerLocalIP' => $pollerLocalIP]);

            foreach ($relayCandidates as $c) {
                $stmt = $this->db->prepare("UPDATE DeviceCommands SET status = 'in_flight', pollerBTAddress = :poller, deliveredTime = NOW(), updateTime = NOW()
                    WHERE id = :id AND status = 'pending'");
                $stmt->execute(['poller' => $btAddress, 'id' => $c['id']]);
                if ($stmt->rowCount() === 0) continue;

                $commands[] = [
                    'commandId' => (int)$c['id'],
                    'targetBtAddress' => $c['targetBTAddress'],
                    'targetLocalIPAddress' => $c['localIPAddress'],
                    'path' => $c['path'],
                    'params' => $c['params'] === null ? null : json_decode($c['params'], true),
                ];
            }
        }

        return $commands;
    }

    /**
     * A poller's report on a command it was handed. Success -> done, remember the pairing. Failure on a
     * non-idempotent command (isIdempotent=false, from the device's own catalog report) -> done, no requeue:
     * a device that reboots before POSTing a result must not get restarted/shut down/wiped twice. Failure on
     * an idempotent command -> back to pending so a later poll can try a different relay candidate.
     */
    public function RecordCommandResult($commandId, $pollerBTAddress, $targetBTAddress, $status, $result) {
        $rows = $this->QueryAll("SELECT id, targetBTAddress, pollerBTAddress, isIdempotent, status FROM DeviceCommands WHERE id = :id", ['id' => $commandId]);
        if (!$rows) throw new InvalidArgumentException("No command with id $commandId");
        $cmd = $rows[0];
        if ($cmd['status'] !== 'in_flight' || $cmd['pollerBTAddress'] !== $pollerBTAddress || $cmd['targetBTAddress'] !== $targetBTAddress) {
            throw new InvalidArgumentException("Command $commandId is not in-flight for poller $pollerBTAddress/target $targetBTAddress");
        }

        $success = is_numeric($status) && (int)$status >= 200 && (int)$status < 300;
        $resultText = is_string($result) ? $result : json_encode($result);

        if ($success) {
            $this->RunSql("UPDATE DeviceCommands SET status = 'done', resultStatus = :status, resultText = :result, resultTime = NOW(), updateTime = NOW() WHERE id = :id",
                ['status' => (int)$status, 'result' => $resultText, 'id' => $commandId]);
        } elseif ($cmd['isIdempotent']) {
            $this->RunSql("UPDATE DeviceCommands SET status = 'pending', pollerBTAddress = NULL, resultStatus = :status, resultText = :result, resultTime = NOW(), updateTime = NOW() WHERE id = :id",
                ['status' => (int)$status, 'result' => $resultText, 'id' => $commandId]);
        } else {
            $this->RunSql("UPDATE DeviceCommands SET status = 'done', resultStatus = :status, resultText = :result, resultTime = NOW(), updateTime = NOW() WHERE id = :id",
                ['status' => (int)$status, 'result' => $resultText, 'id' => $commandId]);
        }

        $column = $success ? 'lastSuccessTime' : 'lastFailureTime';
        $this->RunSql("INSERT INTO DevicePollerLinks (pollerBTAddress, targetBTAddress, $column, updateTime, createdTime)
            VALUES (:poller, :target, NOW(), NOW(), NOW())
            ON DUPLICATE KEY UPDATE $column = NOW(), updateTime = NOW()", ['poller' => $pollerBTAddress, 'target' => $targetBTAddress]);
    }

    /**
     * Check if the current session user has competition view access (any role including 'view').
     * Admins and creators always pass.
     */
    public function requireCompetitionViewAccess($response, $competitionId) {
        if (!empty($_SESSION['userIsAdmin'])) return null;
        $compCls = Competition::class;
        $competition = $this->Get($compCls, $compCls::$tableName, $competitionId);
        if (!$competition) {
            $res = new CommandResponse(); $res->code = 1; $res->message = "Competition not found";
            $response->getBody()->write(json_encode($res));
            return $response->withStatus(404);
        }
        if ($competition->createdByUserId == $_SESSION['userId']) return null;
        try {
            $compAccessCls = CompetitionAccess::class;
            $sql = "SELECT * FROM {$compAccessCls::$tableName} WHERE competitionId = :competitionId AND UserId = :UserId";
            $access = $this->GetBySql($compAccessCls, $sql, ['competitionId' => $competitionId, 'UserId' => $_SESSION['userId']]);
            if ($access) return null;
        } catch (\PDOException $e) {}
        $res = new CommandResponse(); $res->code = 3; $res->message = "You do not have access to this competition";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(403);
    }

    /**
     * Check if the current session user has competition edit access ('edit' role only).
     * Admins and creators always pass. Others must have an 'edit' role grant.
     */
    public function requireCompetitionEditAccess($response, $competitionId) {
        if (!empty($_SESSION['userIsAdmin'])) return null;
        $compCls = Competition::class;
        $competition = $this->Get($compCls, $compCls::$tableName, $competitionId);
        if (!$competition) {
            $res = new CommandResponse(); $res->code = 1; $res->message = "Competition not found";
            $response->getBody()->write(json_encode($res));
            return $response->withStatus(404);
        }
        if ($competition->createdByUserId == $_SESSION['userId']) return null;
        try {
            $compAccessCls = CompetitionAccess::class;
            $sql = "SELECT * FROM {$compAccessCls::$tableName} WHERE competitionId = :competitionId AND UserId = :UserId AND accessRole = 'edit'";
            $access = $this->GetBySql($compAccessCls, $sql, ['competitionId' => $competitionId, 'UserId' => $_SESSION['userId']]);
            if ($access) return null;
        } catch (\PDOException $e) {}
        $res = new CommandResponse(); $res->code = 3; $res->message = "You need edit access for this action";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(403);
    }

    /**
     * Check if the current session user has device access.
     * Admins always pass. Others must have a DeviceAccesses row.
     *
     * @param object $response The PSR-7 response object
     * @param string $BTAddress
     * @return object|null Returns response with error status if denied, null if authorized
     */
    public function requireDeviceAccess($response, $BTAddress) {
        if (!empty($_SESSION['userIsAdmin'])) return null;

        $deviceAccessCls = DeviceAccess::class;
        $checkSql = "SELECT * FROM {$deviceAccessCls::$tableName} WHERE BTAddress = :BTAddress AND UserId = :UserId";
        $access = $this->GetBySql($deviceAccessCls, $checkSql, [
            'BTAddress' => $BTAddress,
            'UserId' => $_SESSION['userId']
        ]);
        if ($access) return null;

        $res = new CommandResponse();
        $res->code = 4;
        $res->message = "You do not have access to this device";
        $response->getBody()->write(json_encode($res));
        return $response->withStatus(403);
    }

}

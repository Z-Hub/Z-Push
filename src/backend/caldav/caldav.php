<?php
/***********************************************
* File      :   caldav.php
* Project   :   PHP-Push
* Descr     :   This backend is based on 'BackendDiff' and implements a CalDAV interface
*
* Created   :   29.03.2012
*
* Copyright 2012 - 2014 Jean-Louis Dupond
* Copyright 2024 - 2026 Mat Wilson
*
* Jean-Louis Dupond released this code as AGPLv3 here: https://github.com/dupondje/PHP-Push-2/issues/93
*
* This program is free software: you can redistribute it and/or modify
* it under the terms of the GNU Affero General Public License, version 3,
* as published by the Free Software Foundation.
*
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU Affero General Public License for more details.
*
* You should have received a copy of the GNU Affero General Public License
* along with this program.  If not, see <http://www.gnu.org/licenses/>.
*
* Consult LICENSE file for details
************************************************/

// config file
require_once("backend/caldav/config.php");

class BackendCalDAV extends BackendDiff {
    /**
     * @var CalDAVClient
     */
    private $_caldav;
    private $_caldav_path;
    private $_collection = array();

    private $changessinkinit;
    private $sinkdata;
    private $sinkmax;

    /**
     * Constructor
     */
    public function __construct() {
        if (!function_exists("curl_init")) {
            throw new FatalException("BackendCalDAV(): php-curl is not found", 0, null, LOGLEVEL_FATAL);
        }

        $this->changessinkinit = false;
        $this->sinkdata = array();
        $this->sinkmax = array();
    }

    /**
     * Login to the CalDAV backend
     * @see IBackend::Logon()
     */
    public function Logon($username, $domain, $password) {
        $encodedusername = Utils::urlEncodePathSegment($username);
        $encodedlocalpartfromemail = Utils::urlEncodePathSegment(Utils::GetLocalPartFromEmail($username));
        $this->_caldav_path = str_replace('%u', $encodedusername, str_replace('%l', $encodedlocalpartfromemail, CALDAV_PATH));
        $url = sprintf("%s://%s:%d%s", CALDAV_PROTOCOL, CALDAV_SERVER, CALDAV_PORT, $this->_caldav_path);
        $this->_caldav = new CalDAVClient($url, $username, $password);
        if ($connected = $this->_caldav->CheckConnection()) {
            ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->Logon(): User '%s' is authenticated on CalDAV '%s'", $username, $url));
        }
        else {
            ZLog::Write(LOGLEVEL_WARN, sprintf("BackendCalDAV->Logon(): User '%s' is not authenticated on CalDAV '%s'", $username, $url));
        }

        return $connected;
    }

    /**
     * The connections to CalDAV are always directly closed. So nothing special needs to happen here.
     * @see IBackend::Logoff()
     */
    public function Logoff() {
        if ($this->_caldav != null) {
            $this->_caldav->Disconnect();
            unset($this->_caldav);
        }

        $this->SaveStorages();

        unset($this->sinkdata);
        unset($this->sinkmax);

        ZLog::Write(LOGLEVEL_DEBUG, "BackendCalDAV->Logoff(): disconnected from CALDAV server");

        return true;
    }

    /**
     * CalDAV doesn't need to handle SendMail
     * @see IBackend::SendMail()
     */
    public function SendMail($sm) {
        return false;
    }

    /**
     * No attachments in CalDAV
     * @see IBackend::GetAttachmentData()
     */
    public function GetAttachmentData($attname) {
        return false;
    }

    /**
     * Deletes are always permanent deletes. Messages doesn't get moved.
     * @see IBackend::GetWasteBasket()
     */
    public function GetWasteBasket() {
        return false;
    }

    /**
     * Get a list of all the folders we are going to sync.
     * Each caldav calendar can contain tasks (prefix T) and events (prefix C), so duplicate each calendar found.
     * @see BackendDiff::GetFolderList()
     */
    public function GetFolderList() {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->GetFolderList(): Getting all folders."));
        $folders = array();
        $calendars = $this->_caldav->FindCalendars();
        foreach ($calendars as $val) {
            if ($this->GetFolderIsIncluded($val->url) == false) {
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV::GetFolderList() Excluded folder '%s'", $val->url));
                continue;
            }
            ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV::GetFolderList() Included folder '%s'", $val->url));

            $fpath = explode("/", $val->url, -1);
            if (is_array($fpath)) {
                $folderid = array_pop($fpath);
                $id = "C" . $folderid;
                $folders[] = $this->StatFolder($id);
                $id = "T" . $folderid;
                $folders[] = $this->StatFolder($id);
            }
        }
        return $folders;
    }

    /**
     * Returning a SyncFolder
     * @see BackendDiff::GetFolder()
     */
    public function GetFolder($id) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->GetFolder('%s')", $id));
        $val = $this->_caldav->GetCalendarDetails($this->_caldav_path . substr($id, 1) .  "/");
        $folder = new SyncFolder();
        $folder->parentid = "0";
        $folder->displayname = $val->displayname;
        $folder->serverid = $id;
        if ($id[0] == "C") {
            if (defined('CALDAV_PERSONAL') && strcasecmp(substr($id, 1), CALDAV_PERSONAL) == 0) {
                $folder->type = SYNC_FOLDER_TYPE_APPOINTMENT;
            }
            else {
                $folder->type = SYNC_FOLDER_TYPE_USER_APPOINTMENT;
            }
        }
        else {
            if (defined('CALDAV_PERSONAL') && strcasecmp(substr($id, 1), CALDAV_PERSONAL) == 0) {
                $folder->type = SYNC_FOLDER_TYPE_TASK;
            }
            else {
                $folder->type = SYNC_FOLDER_TYPE_USER_TASK;
            }
        }
        return $folder;
    }

    /**
     * Returns information on the folder.
     * @see BackendDiff::StatFolder()
     */
    public function StatFolder($id) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->StatFolder('%s')", $id));
        $val = $this->GetFolder($id);
        $folder = array();
        $folder["id"] = $id;
        $folder["parent"] = $val->parentid;
        $folder["mod"] = $val->serverid;
        return $folder;
    }

    /**
     * ChangeFolder is not supported under CalDAV
     * @see BackendDiff::ChangeFolder()
     */
    public function ChangeFolder($folderid, $oldid, $displayname, $type) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->ChangeFolder('%s','%s','%s','%s')", $folderid, $oldid, $displayname, $type));
        return false;
    }

    /**
     * DeleteFolder is not supported under CalDAV
     * @see BackendDiff::DeleteFolder()
     */
    public function DeleteFolder($id, $parentid) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->DeleteFolder('%s','%s')", $id, $parentid));
        return false;
    }

    /**
     * Get a list of all the messages.
     * @see BackendDiff::GetMessageList()
     */
    public function GetMessageList($folderid, $cutoffdate) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->GetMessageList('%s','%s')", $folderid, $cutoffdate));

        /* Calculating the range of events we want to sync */
        $begin = gmdate("Ymd\THis\Z", $cutoffdate);
        $finish = gmdate("Ymd\THis\Z", CALDAV_MAX_SYNC_PERIOD);

        $path = $this->_caldav_path . substr($folderid, 1) . "/";
        if ($folderid[0] == "C") {
            $msgs = $this->_caldav->GetEventsList($begin, $finish, $path);
        }
        else {
            $msgs = $this->_caldav->GetTodosList(null, null, null, null, $path);
        }

        $messages = array();
        foreach ($msgs as $e) {
            $id = $e['href'];
            $this->_collection[$id] = $e;
            $messages[] = $this->StatMessage($folderid, $id);
        }
        return $messages;
    }

    /**
     * Get a SyncObject by its ID
     * @see BackendDiff::GetMessage()
     */
    public function GetMessage($folderid, $id, $contentparameters) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->GetMessage('%s','%s')", $folderid,  $id));
        $path = $this->_caldav_path . substr($folderid, 1) . "/";
        $href = $path . $id;
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->GetMessage Querying server for message with href '%s' in folder '%s'", $href, $path));
        $messages = $this->_caldav->CalendarMultiget( array( $href ), $path );
        if (!isset($messages[$href]) || $messages[$href] == '') {
            //we don't have any ical information, return false so that the diff backend raises an exception
            return false;
        }
        $data = $messages[ $href ];
        unset ($messages, $href);
        if ($folderid[0] == "C") {
            return $this->_ParseVEventToAS($data, $contentparameters);
        }
        if ($folderid[0] == "T") {
            return $this->_ParseVTodoToAS($data, $contentparameters);
        }
        return false;
    }

    /**
     * Return id, flags and mod of a messageid
     * @see BackendDiff::StatMessage()
     */
    public function StatMessage($folderid, $id) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->StatMessage('%s','%s')", $folderid,  $id));
        $type = "VEVENT";
        if ($folderid[0] == "T") {
            $type = "VTODO";
        }
        $data = null;
        if (array_key_exists($id, $this->_collection)) {
            $data = $this->_collection[$id];
        }
        else {
            $path = $this->_caldav_path . substr($folderid, 1) . "/";
            ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->StatMessage Data doesn't exist for this item, querying caldav server for uid '%s' in folder '%s'", substr($id, 0, strlen($id)-4), $path));
            $e = $this->_caldav->GetEntryByUid(substr($id, 0, strlen($id)-4), $path, $type);
            if ($e == null && count($e) <= 0) {
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->StatMessage No item on server with uid '%s' in folder '%s'", substr($id, 0, strlen($id)-4), $path));
                return;
            }
            $data = $e[0];
        }
        $message = array();
        $message['id'] = $data['href'];
        $message['flags'] = "1";
        $message['mod'] = $data['etag'];
        return $message;
    }

    /**
     * Change/Add a message with contents received from ActiveSync
     * @see BackendDiff::ChangeMessage()
     */
    public function ChangeMessage($folderid, $id, $message, $contentParameters) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->ChangeMessage('%s','%s')", $folderid,  $id));

        if ($id) {
            $mod = $this->StatMessage($folderid, $id);
            $etag = $mod['mod'];
        }
        else {
            $etag = "*";
            $id = sprintf("%s-%s.ics", gmdate("Ymd\THis\Z"), hash("md5", microtime()));
        }

        $url = $this->_caldav_path . substr($folderid, 1) . "/" . $id;

        if ($etag != "*" && $folderid[0] == "C" && Request::GetProtocolVersion() >= 16.0) {
            $data = $this->_MergeASIntoVCalendar($message, $folderid, $id);
        }
        else {
            if ($folderid[0] == "C" && Request::GetProtocolVersion() >= 16.0 && $message->alldayevent == 1) {
                $this->_NormalizeAllday($message, array("starttime" => true, "endtime" => true));
            }
            $data = $this->_ParseASToVCalendar($message, $folderid, substr($id, 0, strlen($id) - 4));
        }

        $etag_new = $this->CreateUpdateCalendar($data, $url, $etag);

        $item = array();
        $item['href'] = $id;
        $item['etag'] = $etag_new;
        $item['data'] = $data;
        $this->_collection[$id] = $item;

        return $this->StatMessage($folderid, $id);
    }

    /**
     * Change the read flag is not supported.
     * @see BackendDiff::SetReadFlag()
     */
    public function SetReadFlag($folderid, $id, $flags, $contentParameters) {
        return false;
    }

    /**
     * Delete a message from the CalDAV server.
     * @see BackendDiff::DeleteMessage()
     */
    public function DeleteMessage($folderid, $id, $contentParameters) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->DeleteMessage('%s','%s')", $folderid,  $id));
        $url = $this->_caldav_path . substr($folderid, 1) . "/" . $id;
        $http_status_code = $this->_caldav->DoDELETERequest($url);
        return $http_status_code == "204";
    }

    /**
     * Move a message by fetching it, trying to create a copy
     * into another collection and deleting the original.
     * @see BackendDiff::MoveMessage()
     */
    public function MoveMessage($folderid, $id, $newfolderid, $contentParameters) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->MoveMessage('%s','%s','%s')", $folderid, $id, $newfolderid));

        if ($folderid == $newfolderid) {
            throw new StatusException(sprintf("BackendCalDAV->MoveMessage('%s','%s','%s'): Error, destination folder is source folder. Canceling the move.", $folderid, $id, $newfolderid), SYNC_MOVEITEMSSTATUS_SAMESOURCEANDDEST);
        }

        // get source message
        $path = $this->_caldav_path . substr($folderid, 1) . "/";
        $href = $path . $id;

        $messages = $this->_caldav->CalendarMultiget( array( $href ), $path );
        $data = $messages[$href];

        if (!isset($data) || $data == '') {
            throw new StatusException(sprintf("BackendIMAP->MoveMessage('%s','%s','%s'): Error, unable to retrieve source message.", $folderid, $id, $newfolderid), SYNC_MOVEITEMSSTATUS_INVALIDSOURCEID);
        }
        unset($messages, $href);

        // create copy in destination folder with new id
        $newId = sprintf("%s-%s.ics", gmdate("Ymd\THis\Z"), hash("md5", microtime()));
        $path = sprintf("%s%s/%s", $this->_caldav_path, substr($newfolderid, 1), $newId);
        $etag = "*";

        $etag_new = $this->_caldav->DoPUTRequest($path, $data, $etag);
        unset($data);

        if ($etag_new != null) {
            ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->MoveMessage(): Created message copy '%s' in destination folder.", $newId));

            if($this->DeleteMessage($folderid, $id, $contentParameters)) {
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->MoveMessage(): Deleted source message '%s', MoveMessage() complete.", $id));
                return $newId;
            }
            else {
                throw new StatusException(sprintf("BackendCalDAV->MoveMessage('%s','%s','%s'): Error, deletion of source message failed, duplicates may exist.", $folderid, $id, $newfolderid), SYNC_MOVEITEMSSTATUS_SOURCEORDESTLOCKED);
            }
        }
        else {
            throw new StatusException(sprintf("BackendCalDAV->MoveMessage('%s','%s','%s'): Error, copy to destination folder failed.", $folderid, $id, $newfolderid), SYNC_MOVEITEMSSTATUS_CANNOTMOVE);
        }
    }

    /**
     * Create or Update one event
     *
     * @access public
     * @param $data     string      VCALENDAR text
     * @param $url      string      URL for the calendar, if false a new calendar object is created
     * @param $etag     string      ETAG for the calendar, if '*' is a new object
     * @return array
     */
    public function CreateUpdateCalendar($data, $url = false, $etag = "*") {
        if ($url === false) {
            $url = sprintf("%s%s/%s-%s.ics", $this->_caldav_path, CALDAV_PERSONAL, gmdate("Ymd\THis\Z"), hash("md5", microtime()));
            $etag = "*";
        }

        return $this->_caldav->DoPUTRequest($url, $data, $etag);
    }

    /**
     * Deletes one VCALENDAR
     *
     * @access public
     * @param $id       string      ID of the VCALENDAR
     * @return boolean
     */
    public function DeleteCalendar($id) {
        $http_status_code = $this->_caldav->DoDELETERequest(sprintf("%s%s/%s", $this->_caldav_path, CALDAV_PERSONAL, $id));
        return $http_status_code == "204";
    }

    /**
     * Finds one VCALENDAR
     *
     * @access public
     * @param $uid      string      UID attribute
     * @return array
     */
    public function FindCalendar($uid) {
        $filter = sprintf("<C:filter><C:comp-filter name=\"VCALENDAR\"><C:comp-filter name=\"VEVENT\"><C:prop-filter name=\"UID\"><C:text-match>%s</C:text-match></C:prop-filter></C:comp-filter></C:comp-filter></C:filter>", $uid);

        $events = $this->_caldav->DoCalendarQuery($filter, sprintf("%s%s", $this->_caldav_path, CALDAV_PERSONAL));

        return $events;
    }

    /**
     * Resolves recipients
     *
     * @param SyncObject        $resolveRecipients
     *
     * @access public
     * @return SyncObject       $resolveRecipients
     */
    public function ResolveRecipients($resolveRecipients) {
        // TODO:
        return false;
    }

    /**
     * Indicates which AS version is supported by the backend.
     *
     * @access public
     * @return string       AS version constant
     */
    public function GetSupportedASVersion() {
        return ZPush::ASV_161;
    }

    /**
     * Indicates if the backend has a ChangesSink.
     * A sink is an active notification mechanism which does not need polling.
     * The CalDAV backend simulates a sink by polling revision dates from the events or use the native sync-collection.
     *
     * @access public
     * @return boolean
     */
    public function HasChangesSink() {
        return true;
    }

    /**
     * The folder should be considered by the sink.
     * Folders which were not initialized should not result in a notification
     * of IBackend->ChangesSink().
     *
     * @param string        $folderid
     *
     * @access public
     * @return boolean      false if found can not be found
     */
    public function ChangesSinkInitialize($folderid) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->ChangesSinkInitialize(): folderid '%s'", $folderid));

        // We don't need the actual events, we only need to get the changes since this moment
        $init_ok = true;
        $url = $this->_caldav_path . substr($folderid, 1) . "/";
        $this->sinkdata[$folderid] = $this->_caldav->GetSync($url, true, CALDAV_SUPPORTS_SYNC);
        if (CALDAV_SUPPORTS_SYNC) {
            // we don't need to store the sinkdata if the caldav server supports native sync
            unset($this->sinkdata[$url]);
            $this->sinkdata[$folderid] = array();
        }

        $this->changessinkinit = $init_ok;
        $this->sinkmax = array();

        return $this->changessinkinit;
    }

    /**
     * The actual ChangesSink.
     * For max. the $timeout value this method should block and if no changes
     * are available return an empty array.
     * If changes are available a list of folderids is expected.
     *
     * @param int           $timeout        max. amount of seconds to block
     *
     * @access public
     * @return array
     */
    public function ChangesSink($timeout = 30) {
        $notifications = array();
        $stopat = time() + $timeout - 1;

        //We can get here and the ChangesSink not be initialized yet
        if (!$this->changessinkinit) {
            ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->ChangesSink - Not initialized ChangesSink, sleep and exit"));
            // We sleep and do nothing else
            sleep($timeout);
            return $notifications;
        }

        // only check once to reduce pressure in the DAV server
        foreach ($this->sinkdata as $k => $v) {
            $changed = false;

            $url = $this->_caldav_path . substr($k, 1) . "/";
            $response = $this->_caldav->GetSync($url, false, CALDAV_SUPPORTS_SYNC);

            if (CALDAV_SUPPORTS_SYNC) {
                if (count($response) > 0) {
                    $changed = true;
                }
            }
            else {
                // If the numbers of events are different, we know for sure, there are changes
                if (count($response) != count($v)) {
                    $changed = true;
                }
                else {
                    // If the numbers of events are equals, we compare the biggest date
                    // FIXME: we are comparing strings no dates
                    if (!isset($this->sinkmax[$k])) {
                        $this->sinkmax[$k] = '';
                        for ($i = 0; $i < count($v); $i++) {
                            if ($v[$i]['getlastmodified'] > $this->sinkmax[$k]) {
                                $this->sinkmax[$k] = $v[$i]['getlastmodified'];
                            }
                        }
                    }

                    for ($i = 0; $i < count($response); $i++) {
                        if ($response[$i]['getlastmodified'] > $this->sinkmax[$k]) {
                            $changed = true;
                        }
                    }
                }
            }

            if ($changed) {
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->ChangesSink - Changes detected"));
                $notifications[] = $k;
            }
        }

        // Wait to timeout
        if (empty($notifications)) {
            while ($stopat > time()) {
                sleep(1);
            }
        }

        return $notifications;
    }


    /**
     * Convert a iCAL VEvent to ActiveSync format
     * @param ical_vevent $data
     * @param ContentParameters $contentparameters
     * @return SyncAppointment
     */
    private function _ParseVEventToAS($data, $contentparameters) {
        ZLog::Write(LOGLEVEL_DEBUG, "BackendCalDAV->_ParseVEventToAS(): Parsing VEvent");

        $truncsize = Utils::GetTruncSize($contentparameters->GetTruncation());
        $message = new SyncAppointment();

        $ical = new iCalComponent($data);

        $vevents = $ical->GetComponents("VEVENT");
        // First check the main vevent to determine time zone and all-day
        $message->alldayevent = "0";
        $message->timezone = date_default_timezone_get();
        foreach ($vevents as $event) {
            if (count($event->GetProperties("RECURRENCE-ID")) > 0) {
                continue;
            }
            if (strlen($event->GetPValue("DTSTART")) == 8
                || strlen($event->GetPValue("DTEND")) == 8
                || $event->GetPValue("X-MICROSOFT-CDO-ALLDAYEVENT") == "TRUE"
            ) {
                $message->alldayevent = "1";
            }
            $message->timezone = TimezoneUtil::GetPhpSupportedTimezone($event->GetPParamValue("DTSTART", "TZID"));
            break;
        }
        // Now process all vevents
        foreach ($vevents as $event) {
            $rec = $event->GetProperties("RECURRENCE-ID");
            if (count($rec) > 0) {
                $recurrence_id = reset($rec);
                $exception = new SyncAppointmentException();
                $exception = $this->_ParseVEventToSyncObject($event, $exception, $truncsize);

                if ($recurrence_id->GetParameterValue("TZID")){
                    $rec_tzid = $recurrence_id->GetParameterValue("TZID");
                }
                else {
                    $rec_tzid = $message->timezone;
                }

                $exception->exceptionstarttime = $exception->instanceid = TimezoneUtil::MakeUTCDate($recurrence_id->Value(), $rec_tzid);
                $exception->deleted = "0";
                if (!isset($message->exceptions)) {
                    $message->exceptions = array();
                }
                $message->exceptions[] = $exception;
            }
            else {
                $message = $this->_ParseVEventToSyncObject($event, $message, $truncsize);
            }
        }
        $message->timezone = $this->_GetTimezoneString($message->timezone);
        return $message;
    }

    /**
     * Parse 1 VEvent
     * @param ical_vevent $event
     * @param SyncAppointment(Exception) $message
     * @param int $truncsize
     */
    private function _ParseVEventToSyncObject($event, $message, $truncsize) {

        // get user details
        $userDetails = ZPush::GetBackend()->GetCurrentUsername();

        // track vevent involvement
        $userIsAttendee = false;
        $userIsOrganizer = false;

        $properties = $event->GetProperties();
        foreach ($properties as $property) {
            switch ($property->Name()) {
                case "LAST-MODIFIED":
                    $message->dtstamp = TimezoneUtil::MakeUTCDate($property->Value());
                    break;

                case "DTSTART":
                    $message->starttime = TimezoneUtil::MakeUTCDate($property->Value(), TimezoneUtil::GetPhpSupportedTimezone($property->GetParameterValue("TZID")));
                    break;

                case "SUMMARY":
                    $message->subject = $property->Value();
                    break;

                case "UID":
                    $message->uid = $property->Value();
                    break;

                case "ORGANIZER":
                    $organizerEMail = str_ireplace("MAILTO:", "", $property->Value());
                    if ($organizerEMail) {
                        $message->organizeremail = $organizerEMail;
                        if (strcasecmp($organizerEMail, $userDetails['emailaddress']) == 0) {
                            $userIsOrganizer = true;
                        }
                    }

                    $organizerName = $property->GetParameterValue("CN");
                    if ($organizerName) {
                        $message->organizername = $organizerName;
                        if (strcasecmp($organizerName, $userDetails['fullname']) == 0) {
                            $userIsOrganizer = true;
                        }
                    }
                    break;

                case "LOCATION":
                    // AS 16 uses AirSyncBase:Location
                    if (Request::GetProtocolVersion() >= 16.0) {
                        if (!isset($message->location2)) {
                            $message->location2 = new SyncLocation();
                        }
                        $message->location2->displayname = $property->Value();
                    }
                    else {
                        $message->location = $property->Value();
                    }
                    break;

                case "GEO":
                case "X-APPLE-STRUCTURED-LOCATION":
                    // GEO:46.5;6.6 or X-APPLE-STRUCTURED-LOCATION;VALUE=URI;...:geo:46.5,6.6
                    if (Request::GetProtocolVersion() >= 16.0 && preg_match('/^(?:geo:)?(-?[\d.]+)[;,](-?[\d.]+)/i', $property->Value(), $coordinates)) {
                        if (!isset($message->location2)) {
                            $message->location2 = new SyncLocation();
                        }
                        $message->location2->latitude = $coordinates[1];
                        $message->location2->longitude = $coordinates[2];
                        if ($property->Name() == "GEO") {
                            $locationTitle = (string) $property->GetParameterValue("X-TITLE");
                        }
                    }
                    break;

                case "DTEND":
                    $message->endtime = TimezoneUtil::MakeUTCDate($property->Value(), TimezoneUtil::GetPhpSupportedTimezone($property->GetParameterValue("TZID")));
                    break;

                case "DURATION":
                    // starttime is false if DTSTART could not be parsed, date_add(false) is a TypeError on PHP 8
                    if (!isset($message->endtime) && is_int($message->starttime)) {
                        $start = date_create("@" . $message->starttime);
                        $val = str_replace("+", "", $property->Value());
                        $interval = new DateInterval($val);
                        $message->endtime = date_timestamp_get(date_add($start, $interval));
                    }
                break;

                case "RRULE":
                    $message->recurrence = $this->_ParseRecurrence($property->Value(), "vevent");
                    break;

                case "CLASS":
                    switch ($property->Value()) {
                        case "PUBLIC":
                            $message->sensitivity = "0";
                            break;
                        case "PRIVATE":
                            $message->sensitivity = "2";
                            break;
                        case "CONFIDENTIAL":
                            $message->sensitivity = "3";
                            break;
                    }
                    break;

                case "TRANSP":
                    if(!isset($message->busystatus)){
                        switch ($property->Value()) {
                            case "TRANSPARENT":
                                $message->busystatus = "0";
                                break;
                            case "OPAQUE":
                                $message->busystatus = "2";
                                break;
                        }
                    }
                    break;

                case "X-MICROSOFT-CDO-BUSYSTATUS":
                case "X-MICROSOFT-CDO-INTENDEDSTATUS":
                    switch ($property->Value()) {
                        case "FREE":
                            $message->busystatus = "0";
                            break;
                        case "TENTATIVE":
                            $message->busystatus = "1";
                            break;
                        case "BUSY":
                            $message->busystatus = "2";
                            break;
                        case "OOF":
                            $message->busystatus = "3";
                            break;
                        case "WORKINGELSEWHERE":
                            $message->busystatus = "4";
                            break;
                    }
                    break;

                // SYNC_POOMCAL_MEETINGSTATUS
                // Meetingstatus values
                //  0 = is not a meeting
                //  1 = is a meeting
                //  3 = Meeting received
                //  5 = Meeting is canceled
                //  7 = Meeting is canceled and received
                //  9 = as 1
                // 11 = as 3
                // 13 = as 5
                // 15 = as 7
                case "STATUS":
                    switch ($property->Value()) {
                        case "TENTATIVE":
                        case "CONFIRMED":
                            $message->meetingstatus = "1";
                            break;
                        case "CANCELLED":
                            $message->meetingstatus = "5";
                            break;
                    }
                    break;

                case "ATTENDEE":
                    $attendee = new SyncAttendee();

                    $attendeeEMail = str_ireplace("MAILTO:", "", $property->Value());
                    if ($attendeeEMail) {
                        $attendee->email = $attendeeEMail;
                        if (strcasecmp($attendeeEMail, $userDetails['emailaddress']) == 0) {
                            $userIsAttendee = true;
                        }
                    }

                    $attendeeName = $property->GetParameterValue("CN");
                    if ($attendeeName) {
                        $attendee->name = $attendeeName;
                        if (strcasecmp($attendeeName, $userDetails['fullname']) == 0) {
                            $userIsAttendee = true;
                        }
                    }

                    if (Request::GetProtocolVersion() >= 12.0) {
                        // attendeestatus: 0 = response unknown, 2 = tentative, 3 = accept, 4 = decline, 5 = not responded
                        $attendeeStatus = $property->GetParameterValue("PARTSTAT");
                        if ($attendeeStatus) {
                            switch ($attendeeStatus) {
                                case "TENTATIVE":
                                    $attendee->attendeestatus = "2";
                                    break;
                                case "ACCEPTED":
                                    $attendee->attendeestatus = "3";
                                    break;
                                case "DECLINED":
                                    $attendee->attendeestatus = "4";
                                    break;
                                case "NEEDS-ACTION":
                                    $attendee->attendeestatus = "5";
                                    break;
                            }
                        }

                        // attendeetype: 1 = required, 2 = optional, 3 = resource
                        $attendeeType = $property->GetParameterValue("ROLE");
                        if ($attendeeType) {
                            switch ($attendeeType) {
                                case "REQ-PARTICIPANT":
                                    $attendee->attendeetype = "1";
                                    break;
                                case "OPT-PARTICIPANT":
                                    $attendee->attendeetype = "2";
                                    break;
                                case "NON-PARTICIPANT":
                                    $attendee->attendeetype = "3";
                                    break;
                                case "CHAIR":
                                    break;
                            }
                        }
                    }

                    if (isset($message->attendees) && is_array($message->attendees)) {
                        $message->attendees[] = $attendee;
                    }
                    else {
                        $message->attendees = array($attendee);
                    }
                    break;

                case "DESCRIPTION":
                    if (Request::GetProtocolVersion() >= 12.0) {
                        $message->asbody = new SyncBaseBody();

                        // the DESCRIPTION component is specified to be plain text (RFC5545), for HTML use X-ALT-DESC
                        $data = str_replace("\n", "\r\n", str_replace("\r", "", $property->Value()));

                        // truncate body, if requested
                        if (strlen($data) > $truncsize) {
                            $message->asbody->truncated = 1;
                            $data = Utils::Utf8_truncate($data, $truncsize);
                        }
                        else {
                            $message->asbody->truncated = 0;
                        }
                        $message->asbody->data = StringStreamWrapper::Open($data);
                        $message->asbody->estimatedDataSize = strlen($data);
                        unset($data);

                        // set body type accordingly
                        $message->asbody->type = SYNC_BODYPREFERENCE_PLAIN;
                        $message->nativebodytype = SYNC_BODYPREFERENCE_PLAIN;
                    }
                    else {
                        $body = $property->Value();
                        // truncate body, if requested
                        if(strlen($body) > $truncsize) {
                            $body = Utils::Utf8_truncate($body, $truncsize);
                            $message->bodytruncated = 1;
                        } else {
                            $message->bodytruncated = 0;
                        }
                        $body = str_replace("\n","\r\n", str_replace("\r","",$body));
                        $message->body = $body;
                    }
                    break;

                case "CATEGORIES":
                    $categories = $this->explodeUnescapedDelimiter(",", $property->Value());
                    if (!isset($message->categories)) {
                        $message->categories = $this->unescape($categories);
                    }
                    else {
                        foreach($categories as $category) {
                            $message->categories[] = $this->unescape($category);
                        }
                    }
                    break;

                case "EXDATE":
                    $exceptionDateTimes = explode(",", $property->Value());
                    if (!isset($message->exceptions)) {
                        $message->exceptions = array();
                    }
                    foreach($exceptionDateTimes as $exceptionDateTime) {
                        $exception = new SyncAppointmentException();
                        $exception->deleted = "1";
                        $exception->exceptionstarttime = $exception->instanceid = TimezoneUtil::MakeUTCDate($exceptionDateTime, TimezoneUtil::GetPhpSupportedTimezone($property->GetParameterValue("TZID")));
                        $message->exceptions[] = $exception;
                    }
                    break;

                case "X-MICROSOFT-DISALLOW-COUNTER":
                    if (Request::GetProtocolVersion() >= 14.0) {
                        switch ($property->Value()) {
                            case "TRUE":
                                $message->disallownewtimeproposal = true;
                                break;
                            case "FALSE":
                                $message->disallownewtimeproposal = false;
                                break;
                        }
                    }
                    break;

                //We can ignore the following
                case "PRIORITY":
                case "X-MICROSOFT-CDO-IMPORTANCE":
                case "SEQUENCE":
                case "CREATED":
                case "DTSTAMP":
                case "X-MOZ-GENERATION":
                case "X-MOZ-LASTACK":
                case "X-LIC-ERROR":
                case "RECURRENCE-ID":
                    break;

                default:
                    ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->_ParseVEventToSyncObject(): '%s' is not yet supported.", $property->Name()));
            }
        }

        if (isset($message->location2)) {
            $this->_SplitLocationText($message->location2, isset($locationTitle) ? $locationTitle : "");
            if ((string) $message->location2->displayname === "" && !isset($message->location2->latitude)) {
                unset($message->location2);
            }
        }

        // default busystatus
        if (!isset($message->busystatus)) {
            $message->busystatus = "2";
        }

        // meeting without attendee is an appointment
        if (!isset($message->attendees)) {
            $message->meetingstatus = 0;
        }

        // meeting with attendee
        if ($message->meetingstatus > 0 || !isset($message->meetingstatus)) {
            // set meetingstatus if not already set
            $message->meetingstatus = isset($message->meetingstatus) ? $message->meetingstatus : 1;

            // check if meeting has an organizer set, otherwise fallback to current user
            if (!isset($message->organizeremail)) {
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->_ParseVEventToSyncObject(): No organizeremail defined, using user details"));
                $message->organizeremail = $userDetails['emailaddress'];
                $message->organizername = $userDetails['fullname'];
            }
            // check if user is not organizer but attendee to detect received meeting
            elseif ($userIsAttendee && !$userIsOrganizer) {
                // apply received flag
                $message->meetingstatus |= 0x2;
            }

            // Ensure the organizer name is set
            if (!isset($message->organizername)) {
                $message->organizername = Utils::GetLocalPartFromEmail($message->organizeremail);
            }
        }

        $valarm = current($event->GetComponents("VALARM"));
        if ($valarm) {
            $properties = $valarm->GetProperties();
            foreach ($properties as $property) {
                if ($property->Name() == "TRIGGER") {
                    $parameters = $property->Parameters();
                    if (array_key_exists("VALUE", $parameters) && $parameters["VALUE"] == "DATE-TIME") {
                        // MakeUTCDate() returns false for values it cannot parse, date_diff(false) is a TypeError on PHP 8
                        $trigger = TimezoneUtil::MakeUTCDate($property->Value());
                        if (is_int($trigger) && is_int($message->starttime)) {
                            $interval = date_diff(date_create("@" . $message->starttime), date_create("@" . $trigger));
                            $message->reminder = $interval->format("%i") + $interval->format("%h") * 60 + intval($interval->format("%a")) * 60 * 24;
                        }
                    }
                    elseif (!array_key_exists("VALUE", $parameters) || $parameters["VALUE"] == "DURATION") {
                        $val = $property->Value();
                        // only use negative values, because reminder = minutes before calendar item start
                        if ($val[0] == '-') {
                            $interval = new DateInterval(substr($val, 1));
                            $message->reminder = $interval->format("%i") + $interval->format("%h") * 60 + $interval->format("%d") * 60 * 24;
                        }
                    }
                }
            }
        }

        return $message;
    }

    /**
     * Parse a RRULE
     * @param string $rrulestr
     */
    private function _ParseRecurrence($rrulestr, $type) {
        $recurrence = new SyncRecurrence();
        if ($type == "vtodo") {
            $recurrence = new SyncTaskRecurrence();
        }
        $rrules = explode(";", $rrulestr);
        foreach ($rrules as $rrule) {
            $rule = explode("=", $rrule);
            switch ($rule[0]) {
                case "FREQ":
                    switch ($rule[1]) {
                        case "DAILY":
                            $recurrence->type = "0";
                            break;
                        case "WEEKLY":
                            $recurrence->type = "1";
                            break;
                        case "MONTHLY":
                            $recurrence->type = "2";
                            break;
                        case "YEARLY":
                            $recurrence->type = "5";
                    }
                    break;

                case "UNTIL":
                    $recurrence->until = TimezoneUtil::MakeUTCDate($rule[1]);
                    break;

                case "COUNT":
                    $recurrence->occurrences = $rule[1];
                    break;

                case "INTERVAL":
                    $recurrence->interval = $rule[1];
                    break;

                case "BYDAY":
                    $dval = 0;
                    $days = explode(",", $rule[1]);
                    foreach ($days as $day) {
                        if ($recurrence->type == "2") {
                            if (strlen($day) > 2) {
                                $recurrence->weekofmonth = intval($day);
                                $day = substr($day,-2);
                            }
                            else {
                                $recurrence->weekofmonth = 1;
                            }
                            $recurrence->type = "3";
                        }
                        switch ($day) {
                            //   1 = Sunday
                            //   2 = Monday
                            //   4 = Tuesday
                            //   8 = Wednesday
                            //  16 = Thursday
                            //  32 = Friday
                            //  62 = Weekdays  // not in spec: daily weekday recurrence
                            //  64 = Saturday
                            case "SU":
                                $dval += 1;
                                break;
                            case "MO":
                                $dval += 2;
                                break;
                            case "TU":
                                $dval += 4;
                                break;
                            case "WE":
                                $dval += 8;
                                break;
                            case "TH":
                                $dval += 16;
                                break;
                            case "FR":
                                $dval += 32;
                                break;
                            case "SA":
                                $dval += 64;
                                break;
                        }
                    }
                    $recurrence->dayofweek = $dval;
                    break;

                    //Only 1 BYMONTHDAY is supported, so BYMONTHDAY=2,3 will only include 2
                case "BYMONTHDAY":
                    $days = explode(",", $rule[1]);
                    $recurrence->dayofmonth = $days[0];
                    break;

                case "BYMONTH":
                    $recurrence->monthofyear = $rule[1];
                    break;

                default:
                    ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->_ParseRecurrence(): '%s' is not yet supported.", $rule[0]));
            }
        }
        return $recurrence;
    }

    /**
     * Generate a iCAL VCalendar from ActiveSync object.
     * @param string $data
     * @param string $folderid
     * @param string $id
     * @param string $tzid      (opt) timezone to use instead of the one sent by the client
     */
    private function _ParseASToVCalendar($data, $folderid, $id, $tzid = null) {
        $ical = new iCalComponent();
        $ical->SetType("VCALENDAR");
        $ical->AddProperty("VERSION", "2.0");
        $ical->AddProperty("PRODID", "-//z-push-contrib//NONSGML Z-Push-contrib Calendar//EN");
        $ical->AddProperty("CALSCALE", "GREGORIAN");

        if (isset($data->starttime) && ($tzid || (isset($data->timezone) && ($tzid = $this->tzidFromMSTZ($data->timezone, $data->starttime))))) {
            $tzpar = array("TZID" => $tzid);

            // Add timezone
            $vtimezone = new iCalComponent();
            $vtimezone->SetType("VTIMEZONE");
            $vtimezone->AddProperty("TZID", $tzid);
            $timezone = new DateTimeZone($tzid);
            $year = date("Y", $data->starttime);
            $transitions = $timezone->getTransitions(date("U", strtotime($year."0101T000000Z")), date("U", strtotime($year."1231T235959Z")));

            $offset_from = self::phpOffsetToIcalOffset($transitions[0]['offset']);
            for ($i=0; $i<count($transitions); $i++) {
                $offset_to = self::phpOffsetToIcalOffset($transitions[$i]['offset']);
                if ($i == 0) {
                    $offset_from = $offset_to;
                    if (count($transitions) > 1) {
                        continue;
                    }
                }
                $vtransition = new iCalComponent();
                $vtransition->AddProperty("TZOFFSETFROM", $offset_from);
                $vtransition->AddProperty("TZOFFSETTO", $offset_to);
                $offset_from = $offset_to;

                $type = $transitions[$i]['isdst'] == 1 ? "DAYLIGHT" : "STANDARD";
                $vtransition->SetType($type);
                $vtransition->AddProperty("TZNAME", $transitions[$i]['abbr']);
                $vtransition->AddProperty("DTSTART", date("Ymd\THis", $transitions[$i]['ts']));
                $vtimezone->AddComponent($vtransition);
            }
            $ical->AddComponent($vtimezone);
        }
        else {
            $tzid = 'Z';
            $tzpar = null;
        }

        if ($folderid[0] == "C") {
            $vevent = $this->_ParseASEventToVEvent($data, $id, $tzid, $tzpar);
            $vevent->AddProperty("UID", $id);
            $ical->AddComponent($vevent);
            if (isset($data->exceptions) && is_array($data->exceptions)) {
                foreach ($data->exceptions as $exception) {
                    if (isset($exception->deleted) && $exception->deleted == "1") {
                        if ($exdate = $vevent->GetPValue("EXDATE")) {
                            if ($data->alldayevent == 1) {
                                $vevent->SetPValue("EXDATE", $exdate.",".$this->_GetDateFromUTC("Ymd", $exception->exceptionstarttime, $data->timezone), array("VALUE" => "DATE"));
                            }
                            else {
                                $vevent->SetPValue("EXDATE", $exdate.",".$this->DAVDateTimeInTimezone($exception->exceptionstarttime, $tzid), $tzpar);
                            }
                        }
                        else {
                            if ($data->alldayevent == 1) {
                                $vevent->AddProperty("EXDATE", $this->_GetDateFromUTC("Ymd", $exception->exceptionstarttime, $data->timezone), array("VALUE" => "DATE"));
                            }
                            else {
                                $vevent->AddProperty("EXDATE", $this->DAVDateTimeInTimezone($exception->exceptionstarttime, $tzid), $tzpar);
                            }
                        }
                        continue;
                    }

                    // If an element is not specified in the exception element, the element inherits from the top-level element.
                    if (isset($data->busystatus) && !isset($exception->busystatus)) {
                        $exception->busystatus = $data->busystatus;
                    }
                    if (isset($data->meetingstatus) && !isset($exception->meetingstatus)) {
                        $exception->meetingstatus = $data->meetingstatus;
                    }
                    if (isset($data->dtstamp) && !isset($exception->dtstamp)) {
                        $exception->dtstamp = $data->dtstamp;
                    }
                    if (isset($data->starttime) && !isset($exception->starttime)) {
                        $exception->starttime = $data->starttime;
                    }
                    if (isset($data->endtime) && !isset($exception->endtime)) {
                        $exception->endtime = $data->endtime;
                    }
                    if (isset($data->location) && !isset($exception->location)) {
                        $exception->location = $data->location;
                    }
                    if (isset($data->subject) && !isset($exception->subject)) {
                        $exception->subject = $data->subject;
                    }
                    if (isset($data->sensitivity) && !isset($exception->sensitivity)) {
                        $exception->sensitivity = $data->sensitivity;
                    }
                    if (isset($data->reminder) && !isset($exception->reminder)) {
                        $exception->reminder = $data->reminder;
                    }
                    if (isset($data->attendees) && !isset($exception->attendees)) {
                        $exception->attendees = $data->attendees;
                    }

                    $exceptionVEvent = $this->_ParseASEventToVEvent($exception, $id, $tzid, $tzpar);

                    if ($data->alldayevent == 1) {
                        $exceptionVEvent->AddProperty("RECURRENCE-ID", $this->_GetDateFromUTC("Ymd", $exception->exceptionstarttime, $data->timezone), array("VALUE" => "DATE"));
                    }
                    else {
                        $exceptionVEvent->AddProperty("RECURRENCE-ID", $this->DAVDateTimeInTimezone($exception->exceptionstarttime, $tzid), $tzpar);
                    }
                    $exceptionVEvent->AddProperty("UID", $id);
                    $ical->AddComponent($exceptionVEvent);
                }
            }
        }

        if ($folderid[0] == "T") {
            $vtodo = $this->_ParseASTaskToVTodo($data, $id);
            $vtodo->AddProperty("UID", $id);
            $vtodo->AddProperty("DTSTAMP", gmdate("Ymd\THis\Z"));
            $ical->AddComponent($vtodo);
        }

        return $ical->Render();
    }

    /**
     * Get the text for the LOCATION property from an AS 16 location.
     * The first line is the name, followed by the address (like Apple clients do it).
     * @param SyncLocation $location
     * @return string
     */
    private function _GetLocationText($location) {
        $name = trim((string) $location->displayname);
        $street = trim((string) $location->street);
        $address = array($street, trim($location->postalcode . " " . $location->city), $location->state, $location->country);
        $address = implode(", ", array_filter(array_map("trim", array_map("strval", $address)), "strlen"));
        // iOS sends the address as annotation
        if ($address === "") {
            $address = trim((string) $location->annotation);
        }
        // the display name may already contain the address
        if ($address === "" || ($name !== "" && (strpos($name, $address) !== false || ($street !== "" && strpos($name, $street) !== false)))) {
            return $name;
        }
        // do not repeat the name if the address starts with it
        if ($name !== "" && strpos($address, $name . ",") === 0) {
            $address = ltrim(substr($address, strlen($name)), ", ");
        }
        return trim($name . "\n" . $address);
    }

    /**
     * Get the X-TITLE parameter of GEO for a location name, without characters that would need escaping.
     * @param string $name
     * @return string
     */
    private function _GetLocationTitle($name) {
        return trim(str_replace(array('"', "\\", ";", ":"), " ", (string) $name));
    }

    /**
     * Split the LOCATION text into name (displayname) and address (annotation, this is what iOS uses).
     * @param SyncLocation $location    displayname contains the LOCATION text
     * @param string $title             X-TITLE parameter of the coordinates, if available
     */
    private function _SplitLocationText($location, $title) {
        $parts = explode("\n", str_replace("\r\n", "\n", (string) $location->displayname), 2);
        if ($title !== "" && $this->_GetLocationTitle($parts[0]) !== $title) {
            // another client changed the text, so the coordinates belong to the previous location
            $location->latitude = $location->longitude = null;
        }
        if (isset($parts[1]) && trim($parts[1]) !== "") {
            $location->displayname = trim($parts[0]);
            $location->annotation = trim($parts[1]);
        }
    }

    /**
     * Apply an AS 16 change to the existing VCALENDAR.
     *
     * Elements the client did not send are ghosted and keep their value (MS-ASCAL 3.1.5.3). A change or deletion with an
     * InstanceId only affects this occurrence of the series (MS-ASAIRS 2.2.2.25).
     *
     * @param SyncAppointment $data
     * @param string $folderid
     * @param string $id        resource name
     * @throws StatusException
     * @return string           VCALENDAR
     */
    private function _MergeASIntoVCalendar($data, $folderid, $id) {
        $path = $this->_caldav_path . substr($folderid, 1) . "/";
        $messages = $this->_caldav->CalendarMultiget(array($path . $id), $path);
        $cal = $this->_SplitComponent(isset($messages[$path . $id]) ? $messages[$path . $id] : "");
        $master = null;
        foreach ($cal['components'] as $k => $component) {
            if ($component['type'] == "VEVENT" && !$this->_GetLines($component, "RECURRENCE-ID")) {
                $master = $k;
                break;
            }
        }
        if ($master === null) {
            throw new StatusException(sprintf("BackendCalDAV->_MergeASIntoVCalendar('%s','%s'): could not read the existing event", $folderid, $id), $cal['components'] ? SYNC_STATUS_CLIENTSERVERCONVERSATIONERROR : SYNC_STATUS_SERVERERROR);
        }

        $old = $cal['components'][$master];
        $dtstart = new iCalProp($this->_Unfold(current($this->_GetLines($old, "DTSTART"))));
        $allday = strlen($dtstart->Value()) == 8;
        $start = $this->_GetTimestamp($dtstart);
        $end = $start;
        foreach ($this->_GetLines($old, "DTEND") as $line) {
            $end = $this->_GetTimestamp(new iCalProp($this->_Unfold($line)));
        }
        foreach ($this->_GetLines($old, "DURATION") as $line) {
            $duration = new iCalProp($this->_Unfold($line));
            $end = date_create("@" . $start)->add(new DateInterval(ltrim($duration->Value(), "+")))->getTimestamp();
        }

        $sent = $data->GetDecodedVars();
        if (empty($data->dtstamp)) {
            $data->dtstamp = time();
        }

        if (empty($data->instanceid)) {
            $this->_MergeEvent($cal, $master, $data, $sent, $id, $allday, $start, $end);
        }
        else {
            if (!$this->_GetLines($old, "RRULE") && !$this->_GetLines($old, "RDATE")) {
                throw new StatusException(sprintf("BackendCalDAV->_MergeASIntoVCalendar('%s','%s'): InstanceId '%s' sent, but the event is not recurring", $folderid, $id, $data->instanceid), SYNC_STATUS_OBJECTNOTFOUND);
            }
            $this->_MergeOccurrence($cal, $master, $data, $sent, $id, $dtstart, $allday, $start, $end);
        }
        return $this->_JoinComponent($cal);
    }

    /**
     * Apply a change of a single event or of a whole series.
     */
    private function _MergeEvent(&$cal, $master, $data, $sent, $id, $allday, $start, $end) {
        $old = $cal['components'][$master];
        $rrule = current($this->_GetLines($old, "RRULE"));

        // Changing the recurrence pattern or the start or end of a series deletes its exceptions (MS-ASCAL 2.2.2.22)
        $keepExceptions = $rrule !== false;
        if ($rrule !== false && isset($sent['recurrence'])) {
            $prop = new iCalProp($this->_Unfold($rrule));
            if (isset($data->recurrence) && $this->_IsSameRecurrence($data->recurrence, $this->_ParseRecurrence($prop->Value(), "vevent"), $start)) {
                // keep the original rule, it can contain parts ActiveSync does not support
                unset($sent['recurrence']);
            }
            else {
                $keepExceptions = false;
            }
        }
        $newAllday = isset($sent['alldayevent']) ? $data->alldayevent == 1 : $allday;
        if ($newAllday) {
            $this->_NormalizeAllday($data, $sent);
        }
        foreach (array("starttime" => $start, "endtime" => $end) as $var => $value) {
            if (isset($sent[$var]) && ($newAllday != $allday || !$this->_IsSameTime($data->$var, $value, $allday))) {
                $keepExceptions = false;
            }
        }

        // the start and end times depend on each other
        if (isset($sent['starttime']) || isset($sent['endtime']) || $newAllday != $allday) {
            $data->starttime = isset($sent['starttime']) ? $data->starttime : $start;
            $data->endtime = isset($sent['endtime']) ? $data->endtime : $end;
            $data->alldayevent = $newAllday ? 1 : 0;
            $sent['starttime'] = $sent['endtime'] = true;
        }

        $new = $this->_GenerateEvent($cal, $data, $id, $this->_GetEventTimezone($data, $old));
        $new = $this->_KeepGhosted($new, $old, $sent);
        if ($keepExceptions) {
            $new['lines'] = array_merge($new['lines'], $this->_GetLines($old, array("EXDATE", "RDATE", "EXRULE")));
        }

        foreach ($cal['components'] as $k => $component) {
            if ($component['type'] != "VEVENT" || $k === $master) {
                continue;
            }
            if (!$keepExceptions) {
                unset($cal['components'][$k]);
                continue;
            }
            // what an exception had in common with the series, it takes over from the changed series
            foreach (array("subject", "location2", "sensitivity", "asbody", "busystatus", "meetingstatus", "attendees", "categories") as $var) {
                $names = array_keys(array_filter(self::$ghostedProperties, function ($vars) use ($var) {
                    return in_array($var, $vars);
                }));
                if ($this->_GetLines($component, $names) == $this->_GetLines($old, $names)) {
                    $component['lines'] = array_merge($this->_RemoveLines($component, $names), $this->_GetLines($new, $names));
                }
            }
            if ($component['components'] == $old['components']) {
                $component['components'] = $new['components'];
            }
            $cal['components'][$k] = $component;
        }
        $cal['components'][$master] = $new;
    }

    /**
     * Apply the change or deletion of a single occurrence of a series.
     */
    private function _MergeOccurrence(&$cal, $master, $data, $sent, $id, $dtstart, $allday, $start, $end) {
        // InstanceId is the original start time of the occurrence
        $instance = Utils::parseDate($data->instanceid);
        if ($allday) {
            $instance = $this->_GetMidnight($instance);
        }

        $base = null;
        $position = count($cal['components']);
        foreach ($cal['components'] as $k => $component) {
            foreach ($component['type'] == "VEVENT" ? $this->_GetLines($component, "RECURRENCE-ID") : array() as $line) {
                if ($this->_IsSameTime($this->_GetTimestamp(new iCalProp($this->_Unfold($line))), $instance, $allday)) {
                    $base = $component;
                    $position = $k;
                }
            }
        }

        // EXDATE and RECURRENCE-ID have to be in the format of DTSTART
        $time = $allday ? date("Ymd", $instance) : self::DAVDateTimeInTimezone($instance, substr($dtstart->Value(), -1) == "Z" ? "Z" : TimezoneUtil::GetPhpSupportedTimezone($dtstart->GetParameterValue("TZID")));
        preg_match('/^DTSTART((?:;[^=:;]+=(?:"[^"]*"|[^":;]*))*):/i', $this->_Unfold(current($this->_GetLines($cal['components'][$master], "DTSTART"))), $matches);
        $time = $matches[1] . ":" . $time;

        if (!empty($data->instanceiddelete)) {
            unset($cal['components'][$position]);
            $modified = gmdate("Ymd\THis\Z", $data->dtstamp);
            $lines = $this->_RemoveLines($cal['components'][$master], array("DTSTAMP", "LAST-MODIFIED"));
            $cal['components'][$master]['lines'] = array_merge($lines, array("DTSTAMP:" . $modified, "LAST-MODIFIED:" . $modified, "EXDATE" . $time));
            return;
        }

        if ($base === null) {
            // a new exception starts as a copy of the series
            $base = $cal['components'][$master];
            $base['lines'] = $this->_RemoveLines($base, array("DTSTART", "DTEND", "DURATION", "RRULE", "EXDATE", "RDATE", "EXRULE"));
            $data->starttime = isset($sent['starttime']) ? $data->starttime : $instance;
            if (!isset($sent['endtime'])) {
                $data->endtime = $allday ? strtotime("+" . round(($end - $start) / 86400) . " days", $data->starttime) : $data->starttime + $end - $start;
            }
            $sent['starttime'] = $sent['endtime'] = true;
        }
        $data->alldayevent = $allday ? 1 : 0;
        if ($allday) {
            $this->_NormalizeAllday($data, $sent);
        }
        // an occurrence can't be recurring
        $data->recurrence = null;
        unset($sent['recurrence']);

        $new = $this->_KeepGhosted($this->_GenerateEvent($cal, $data, $id, $this->_GetEventTimezone($data, $cal['components'][$master])), $base, $sent);
        $new['lines'][] = "RECURRENCE-ID" . $time;
        $cal['components'][$position] = $new;
    }

    // iCalendar properties and the ActiveSync variables they are generated from
    private static $ghostedProperties = array(
        "DTSTART" => array("starttime"),
        "DTEND" => array("endtime"),
        "DURATION" => array("endtime"),
        "SUMMARY" => array("subject"),
        "LOCATION" => array("location2"),
        "GEO" => array("location2"),
        "X-APPLE-STRUCTURED-LOCATION" => array("location2"),
        "RRULE" => array("recurrence"),
        "CLASS" => array("sensitivity"),
        "DESCRIPTION" => array("asbody", "body", "rtf"),
        "X-ALT-DESC" => array("asbody", "body", "rtf"),
        "TRANSP" => array("busystatus"),
        "X-MICROSOFT-CDO-BUSYSTATUS" => array("busystatus"),
        "X-MICROSOFT-CDO-INTENDEDSTATUS" => array("busystatus"),
        "STATUS" => array("meetingstatus"),
        "X-MICROSOFT-DISALLOW-COUNTER" => array("meetingstatus", "disallownewtimeprop"),
        "ORGANIZER" => array("attendees", "organizeremail"),
        "ATTENDEE" => array("attendees"),
        "CATEGORIES" => array("categories"),
        "X-MICROSOFT-CDO-ALLDAYEVENT" => array("alldayevent", "starttime", "endtime"),
    );

    /**
     * Take over everything from the existing event the client did not send.
     * @param array $new
     * @param array $old
     * @param array $sent   variables sent by the client as keys
     * @return array
     */
    private function _KeepGhosted($new, $old, $sent) {
        // An unchanged location keeps its details
        if (isset($sent['location2']) && $this->_GetValue($new, "LOCATION") === $this->_GetValue($old, "LOCATION") && ($this->_GetLines($old, "X-APPLE-STRUCTURED-LOCATION") || !$this->_GetLines($new, "GEO"))) {
            unset($sent['location2']);
        }

        $kept = array();
        $names = array_unique(array_merge(array_map(array($this, "_GetName"), $old['lines']), array_keys(self::$ghostedProperties)));
        foreach ($names as $name) {
            // set for every change
            if (in_array($name, array("DTSTAMP", "LAST-MODIFIED", "RECURRENCE-ID", "EXDATE", "RDATE", "EXRULE"))) {
                continue;
            }
            if (isset(self::$ghostedProperties[$name]) && array_intersect_key($sent, array_flip(self::$ghostedProperties[$name]))) {
                continue;
            }
            $new['lines'] = $this->_RemoveLines($new, $name);
            $kept = array_merge($kept, $this->_GetLines($old, $name));
        }
        $new['lines'] = array_merge($new['lines'], $kept);

        // VALARM
        if (!isset($sent['reminder'])) {
            $new['components'] = $old['components'];
        }
        return $new;
    }

    /**
     * Generate a VEVENT from the data of the client and add its timezone to the calendar.
     */
    private function _GenerateEvent(&$cal, $data, $id, $tzid) {
        // attendees are only written for a meeting
        if (!empty($data->attendees) && empty($data->meetingstatus)) {
            $data->meetingstatus = 1;
        }
        $data->exceptions = null;
        $generated = $this->_SplitComponent($this->_ParseASToVCalendar($data, "C", substr($id, 0, strlen($id) - 4), $tzid));
        $tzids = array();
        foreach ($cal['components'] as $component) {
            if ($component['type'] == "VTIMEZONE") {
                $tzids[] = $this->_GetValue($component, "TZID");
            }
        }
        foreach ($generated['components'] as $component) {
            if ($component['type'] == "VEVENT") {
                $event = $component;
            }
            elseif (!in_array($this->_GetValue($component, "TZID"), $tzids)) {
                $cal['components'][] = $component;
            }
        }
        return $event;
    }

    /**
     * Split an iCalendar component into its property lines and subcomponents, without changing the text of the lines.
     * @param string $data
     * @return array        array with 'type', 'lines' and 'components'
     */
    private function _SplitComponent($data) {
        $stack = array(array('type' => "", 'lines' => array(), 'components' => array()));
        // don't split folded lines
        foreach (preg_split('/\r?\n(?![ \t])/', trim($data)) as $line) {
            if (stripos($line, "BEGIN:") === 0) {
                $stack[] = array('type' => strtoupper(trim(substr($line, 6))), 'lines' => array(), 'components' => array());
            }
            elseif (stripos($line, "END:") === 0 && count($stack) > 1) {
                $component = array_pop($stack);
                $stack[count($stack) - 1]['components'][] = $component;
            }
            elseif (trim($line) !== "") {
                $stack[count($stack) - 1]['lines'][] = $line;
            }
        }
        return isset($stack[0]['components'][0]) ? $stack[0]['components'][0] : $stack[0];
    }

    private function _JoinComponent($component) {
        $data = "BEGIN:" . $component['type'] . "\r\n";
        foreach ($component['lines'] as $line) {
            $data .= preg_replace('/\r?\n/', "\r\n", $line) . "\r\n";
        }
        // timezones first
        foreach (array(true, false) as $timezones) {
            foreach ($component['components'] as $sub) {
                if (($sub['type'] == "VTIMEZONE") === $timezones) {
                    $data .= $this->_JoinComponent($sub);
                }
            }
        }
        return $data . "END:" . $component['type'] . "\r\n";
    }

    private function _Unfold($line) {
        return preg_replace('/\r?\n[ \t]/', "", $line);
    }

    private function _GetName($line) {
        return strtoupper(preg_replace('/[;:].*$/s', "", $this->_Unfold($line)));
    }

    // $names is one property name or an array of them
    private function _GetLines($component, $names) {
        return array_values(array_filter($component['lines'], function ($line) use ($names) {
            return in_array($this->_GetName($line), (array) $names);
        }));
    }

    private function _RemoveLines($component, $names) {
        return array_values(array_filter($component['lines'], function ($line) use ($names) {
            return !in_array($this->_GetName($line), (array) $names);
        }));
    }

    private function _GetValue($component, $name) {
        foreach ($this->_GetLines($component, $name) as $line) {
            $property = new iCalProp($this->_Unfold($line));
            return $property->Value();
        }
        return null;
    }

    private function _GetTimestamp($property) {
        return TimezoneUtil::MakeUTCDate($property->Value(), TimezoneUtil::GetPhpSupportedTimezone($property->GetParameterValue("TZID")));
    }

    /**
     * Get the timezone for a changed event. The existing one is kept, unless the client sent one with different offsets.
     * @return string|null      null for UTC
     */
    private function _GetEventTimezone($data, $component) {
        $dtstart = new iCalProp($this->_Unfold(current($this->_GetLines($component, "DTSTART"))));
        $tzid = substr($dtstart->Value(), -1) == "Z" ? null : TimezoneUtil::GetPhpSupportedTimezone($dtstart->GetParameterValue("TZID"));
        if (isset($data->timezone) && isset($data->starttime) && ($sent = self::tzidFromMSTZ($data->timezone, $data->starttime))) {
            foreach (array("-01-01", "-07-01") as $day) {
                $date = date_create(gmdate("Y", $data->starttime) . $day, timezone_open("UTC"));
                if ($tzid === null || timezone_offset_get(timezone_open($tzid), $date) != timezone_offset_get(timezone_open($sent), $date)) {
                    return $sent;
                }
            }
        }
        return $tzid;
    }

    /**
     * The date of an all-day event is sent either without a time (AS 16) or as midnight in a timezone.
     */
    private function _GetMidnight($timestamp, $timezone = null) {
        return strtotime($timestamp % 86400 == 0 ? gmdate("Y-m-d", $timestamp) : $this->_GetDateFromUTC("Y-m-d", $timestamp, $timezone));
    }

    private function _NormalizeAllday($data, $sent) {
        foreach (array("starttime", "endtime") as $var) {
            if (isset($sent[$var]) && isset($data->$var)) {
                $data->$var = $this->_GetMidnight($data->$var, $data->timezone);
            }
        }
        $data->timezone = null;
    }

    /**
     * Compare two recurrence patterns, parts that are not set result from the start of the series.
     */
    private function _IsSameRecurrence($a, $b, $start) {
        $patterns = array();
        foreach (array($a, $b) as $recurrence) {
            $byday = !empty($recurrence->weekofmonth);
            $pattern = array(
                $recurrence->type == "3" ? 2 : (int) $recurrence->type,
                max(1, (int) $recurrence->interval),
                (int) $recurrence->occurrences,
                empty($recurrence->until) ? "" : date("Ymd", $recurrence->until),
                (int) $recurrence->weekofmonth,
            );
            if ($recurrence->type == "0" || $recurrence->type == "1" || $byday) {
                $pattern[] = (int) (empty($recurrence->dayofweek) ? ($recurrence->type == "0" ? 0 : 1 << date("w", $start)) : $recurrence->dayofweek);
            }
            else {
                $pattern[] = (int) (empty($recurrence->dayofmonth) ? date("j", $start) : $recurrence->dayofmonth);
            }
            if ($recurrence->type == "5" || $recurrence->type == "6") {
                $pattern[] = (int) (empty($recurrence->monthofyear) ? date("n", $start) : $recurrence->monthofyear);
            }
            $patterns[] = $pattern;
        }
        return $patterns[0] == $patterns[1];
    }

    private function _IsSameTime($a, $b, $allday) {
        return $allday ? date("Ymd", $a) == date("Ymd", $b) : $a == $b;
    }

    /**
     * Generate a VEVENT from a SyncAppointment(Exception).
     * @param string $data
     * @param string $id
     * @param string $tzid
     * @param array $tzpar
     * @return iCalComponent
     */
    private function _ParseASEventToVEvent($data, $id, $tzid, $tzpar) {
        $vevent = new iCalComponent();
        $vevent->SetType("VEVENT");

        if (isset($data->dtstamp)) {
            $vevent->AddProperty("DTSTAMP", gmdate("Ymd\THis\Z", $data->dtstamp));
            $vevent->AddProperty("LAST-MODIFIED", gmdate("Ymd\THis\Z", $data->dtstamp));
        }
        if (isset($data->starttime)) {
            if ($data->alldayevent == 1) {
                $vevent->AddProperty("DTSTART", $this->_GetDateFromUTC("Ymd", $data->starttime, $data->timezone), array("VALUE" => "DATE"));
            }
            else {
                $vevent->AddProperty("DTSTART", $this->DAVDateTimeInTimezone($data->starttime, $tzid), $tzpar);
            }
        }
        if (isset($data->subject)) {
            $vevent->AddProperty("SUMMARY", $data->subject);
        }
        if (isset($data->location)) {
            $vevent->AddProperty("LOCATION", $data->location);
        }
        // AS 16
        elseif (isset($data->location2)) {
            $location = $this->_GetLocationText($data->location2);
            if ($location !== "") {
                $vevent->AddProperty("LOCATION", $location);
            }
            if (is_numeric($data->location2->latitude) && is_numeric($data->location2->longitude)) {
                $title = $this->_GetLocationTitle(strtok($location, "\r\n"));
                $vevent->AddProperty("GEO", $data->location2->latitude . ";" . $data->location2->longitude, $title !== "" ? array("X-TITLE" => '"' . $title . '"') : null);
            }
        }
        if (isset($data->endtime)) {
            if ($data->alldayevent == 1) {
                $vevent->AddProperty("DTEND", $this->_GetDateFromUTC("Ymd", $data->endtime, $data->timezone), array("VALUE" => "DATE"));
                $vevent->AddProperty("X-MICROSOFT-CDO-ALLDAYEVENT", "TRUE");
            }
            else {
                $vevent->AddProperty("DTEND", $this->DAVDateTimeInTimezone($data->endtime, $tzid), $tzpar);
                $vevent->AddProperty("X-MICROSOFT-CDO-ALLDAYEVENT", "FALSE");
            }
        }
        else {
            $vevent->AddProperty("X-MICROSOFT-CDO-ALLDAYEVENT", "TRUE");
        }
        if (isset($data->recurrence)) {
            $vevent->AddProperty("RRULE", $this->_GenerateRecurrence($data->recurrence, $data->alldayevent == 1));
        }
        if (isset($data->sensitivity)) {
            switch ($data->sensitivity) {
                case "0":
                    $vevent->AddProperty("CLASS", "PUBLIC");
                    break;
                case "2":
                    $vevent->AddProperty("CLASS", "PRIVATE");
                    break;
                case "3":
                    $vevent->AddProperty("CLASS", "CONFIDENTIAL");
                    break;
            }
        }
        if (isset($data->reminder) && $data->reminder !== '') {
            $valarm = new iCalComponent();
            $valarm->SetType("VALARM");
            $valarm->AddProperty("ACTION", "DISPLAY");
            $trigger = "-PT" . $data->reminder . "M";
            $valarm->AddProperty("TRIGGER", $trigger);
            $vevent->AddComponent($valarm);
        }
        if (isset($data->rtf)) {
            $rtfparser = new z_RTF();
            $rtfparser->loadrtf(base64_decode($data->rtf));
            $rtfparser->output("ascii");
            $rtfparser->parse();
            $vevent->AddProperty("DESCRIPTION", $rtfparser->out);
        }
        if (isset($data->busystatus) && ((isset($data->meetingstatus) && $data->meetingstatus == 0) || !isset($data->meetingstatus))) {
            switch ($data->busystatus) {
                case "0": //Free
                    $vevent->AddProperty("TRANSP", "TRANSPARENT");
                    $vevent->AddProperty("X-MICROSOFT-CDO-BUSYSTATUS", "FREE");
                    break;
                case "1": //Tentative
                    $vevent->AddProperty("TRANSP", "OPAQUE");
                    $vevent->AddProperty("X-MICROSOFT-CDO-BUSYSTATUS", "TENTATIVE");
                    break;
                case "2": //Busy
                    $vevent->AddProperty("TRANSP", "OPAQUE");
                    $vevent->AddProperty("X-MICROSOFT-CDO-BUSYSTATUS", "BUSY");
                    break;
                case "3": //Out of office
                    $vevent->AddProperty("TRANSP", "OPAQUE");
                    $vevent->AddProperty("X-MICROSOFT-CDO-BUSYSTATUS", "OOF");
                    break;
                case "4": //Working elsewhere (not yet in Android) but not defined in [MS-OXCICAL]
                    $vevent->AddProperty("TRANSP", "TRANSPARENT");
                    $vevent->AddProperty("X-MICROSOFT-CDO-BUSYSTATUS", "WORKINGELSEWHERE");
                    break;
            }
        }
        elseif (isset($data->meetingstatus) && $data->meetingstatus > 0) {
            if (isset($data->busystatus)) {
                switch ($data->busystatus) {
                    case "0": //Free
                        $vevent->AddProperty("TRANSP", "TRANSPARENT");
                        $vevent->AddProperty("X-MICROSOFT-CDO-INTENDEDSTATUS", "FREE");
                        break;
                    case "1": //Tentative
                        $vevent->AddProperty("TRANSP", "OPAQUE");
                        $vevent->AddProperty("X-MICROSOFT-CDO-INTENDEDSTATUS", "TENTATIVE");
                        break;
                    case "2": //Busy
                        $vevent->AddProperty("TRANSP", "OPAQUE");
                        $vevent->AddProperty("X-MICROSOFT-CDO-INTENDEDSTATUS", "BUSY");
                        break;
                    case "3": //Out of office
                        $vevent->AddProperty("TRANSP", "OPAQUE");
                        $vevent->AddProperty("X-MICROSOFT-CDO-INTENDEDSTATUS", "OOF");
                        break;
                    case "4": //Working elsewhere (not yet in Android) but not defined in [MS-OXCICAL]
                        $vevent->AddProperty("TRANSP", "TRANSPARENT");
                        $vevent->AddProperty("X-MICROSOFT-CDO-INTENDEDSTATUS", "WORKINGELSEWHERE");
                        break;
                }
            }
            if (isset($data->disallownewtimeproposal) && $data->disallownewtimeproposal == true) {
                $vevent->AddProperty("X-MICROSOFT-DISALLOW-COUNTER", "TRUE");
            }
            else {
                $vevent->AddProperty("X-MICROSOFT-DISALLOW-COUNTER", "FALSE");
            }
            if ($data->meetingstatus == 1 || $data->meetingstatus == 3) {
                if (isset($data->busystatus)) {
                    if ($data->busystatus == 1) {
                        $vevent->AddProperty("STATUS", "TENTATIVE");
                    }
                    elseif ($data->busystatus == 2 || $data->busystatus == 3) {
                        $vevent->AddProperty("STATUS", "CONFIRMED");
                    }
                }
            }
            elseif ($data->meetingstatus == 5 || $data->meetingstatus == 7) {
                $vevent->AddProperty("STATUS", "CANCELLED");
                $vevent->AddProperty("X-MICROSOFT-DISALLOW-COUNTER", "TRUE");
            }
            if (isset($data->organizeremail) && isset($data->organizername)) {
                $vevent->AddProperty("ORGANIZER", sprintf("MAILTO:%s", $data->organizeremail), array("CN" => $data->organizername));
            }
            elseif (isset($data->organizeremail)) {
                $vevent->AddProperty("ORGANIZER", sprintf("MAILTO:%s", $data->organizeremail));
            }
            else {
                //Some phones doesn't send the organizeremail, so we gotto get it somewhere else.
                $userDetails = ZPush::GetBackend()->GetCurrentUsername();
                $vevent->AddProperty("ORGANIZER", sprintf("MAILTO:%s", $userDetails['emailaddress']), array("CN" => $userDetails['fullname']));
            }
            if (isset($data->attendees) && is_array($data->attendees)) {
                foreach ($data->attendees as $attendee) {
                    $attendeeParameters = array();
                    if (isset($attendee->name)) {
                        $attendeeParameters += array("CN" => $attendee->name);
                    }
                    if (isset($attendee->attendeetype)) {
                        switch($attendee->attendeetype) {
                            case "1":
                                $attendeeParameters += array("ROLE" => "REQ-PARTICIPANT");
                                break;
                            case "2":
                                $attendeeParameters += array("ROLE" => "OPT-PARTICIPANT");
                                break;
                            case "3":
                                $attendeeParameters += array("ROLE" => "NON-PARTICIPANT");
                                break;
                        }
                    }
                    if (isset($attendee->attendeestatus)) {
                        switch($attendee->attendeestatus) {
                            case "0":
                                $attendeeParameters += array("PARTSTAT" => "NEEDS-ACTION");
                                break;
                            case "2":
                                $attendeeParameters += array("PARTSTAT" => "TENTATIVE");
                                break;
                            case "3":
                                $attendeeParameters += array("PARTSTAT" => "ACCEPTED");
                                break;
                            case "4":
                                $attendeeParameters += array("PARTSTAT" => "DECLINED");
                                break;
                            case "5":
                                $attendeeParameters += array("PARTSTAT" => "NEEDS-ACTION");
                                break;
                        }
                    }
                    if (!empty($attendeeParameters)) {
                        $vevent->AddProperty("ATTENDEE", sprintf("MAILTO:%s", $attendee->email), $attendeeParameters);
                    }
                    else {
                        $vevent->AddProperty("ATTENDEE", sprintf("MAILTO:%s", $attendee->email));
                    }
                }
            }
        }
        if (isset($data->body) && strlen($data->body) > 0) {
            $vevent->AddProperty("DESCRIPTION", $data->body);
        }
        if (isset($data->asbody->data)) {
            $asbody = stream_get_contents($data->asbody->data);
            if (strlen($asbody) > 0) {
                $vevent->AddProperty("DESCRIPTION", $asbody);
            }
        }
        if (isset($data->categories) && is_array($data->categories)) {
            $vevent->AddProperty("CATEGORIES", implode(",", $this->escape($data->categories)));
        }

        // X-MICROSOFT-CDO-APPT-SEQUENCE:0
        // X-MICROSOFT-CDO-OWNERAPPTID:2113393086
        // X-MICROSOFT-CDO-IMPORTANCE:1
        // X-MICROSOFT-CDO-INSTTYPE:0


        return $vevent;
    }

    /**
     * Generate Recurrence
     * @param string $rec
     * @param boolean $allday
     */
    private function _GenerateRecurrence($rec, $allday) {
        $rrule = array();
        if (isset($rec->type)) {
            $freq = "";
            switch ($rec->type) {
                case "0":
                    $freq = "DAILY";
                    break;
                case "1":
                    $freq = "WEEKLY";
                    break;
                case "2":
                case "3":
                    $freq = "MONTHLY";
                    break;
                case "5":
                    $freq = "YEARLY";
                    break;
            }
            $rrule[] = "FREQ=" . $freq;
        }
        if (isset($rec->until)) {
            if ($allday) {
                $rrule[] = "UNTIL=" . gmdate("Ymd", $rec->until);
            }
            else {
                $rrule[] = "UNTIL=" . gmdate("Ymd\THis\Z", $rec->until);
            }
        }
        if (isset($rec->occurrences)) {
            $rrule[] = "COUNT=" . $rec->occurrences;
        }
        if (isset($rec->interval)) {
            $rrule[] = "INTERVAL=" . $rec->interval;
        }
        if (isset($rec->dayofweek)) {
            $week = '';
            if (isset($rec->weekofmonth)) {
                $week = $rec->weekofmonth;
            }
            $days = array();
            if (($rec->dayofweek & 1) == 1) {
                if (empty($week)) {
                    $days[] = "SU";
                }
                else {
                    $days[] = $week . "SU";
                }
            }
            if (($rec->dayofweek & 2) == 2) {
                if (empty($week)) {
                    $days[] = "MO";
                }
                else {
                    $days[] = $week . "MO";
                }
            }
            if (($rec->dayofweek & 4) == 4) {
                if (empty($week)) {
                    $days[] = "TU";
                }
                else {
                    $days[] = $week . "TU";
                }
            }
            if (($rec->dayofweek & 8) == 8) {
                if (empty($week)) {
                    $days[] = "WE";
                }
                else {
                    $days[] = $week . "WE";
                }
            }
            if (($rec->dayofweek & 16) == 16) {
                if (empty($week)) {
                    $days[] = "TH";
                }
                else {
                    $days[] = $week . "TH";
                }
            }
            if (($rec->dayofweek & 32) == 32) {
                if (empty($week)) {
                    $days[] = "FR";
                }
                else {
                    $days[] = $week . "FR";
                }
            }
            if (($rec->dayofweek & 64) == 64) {
                if (empty($week)) {
                    $days[] = "SA";
                }
                else {
                    $days[] = $week . "SA";
                }
            }
            $rrule[] = "BYDAY=" . implode(",", $days);
        }
        if (isset($rec->dayofmonth)) {
            $rrule[] = "BYMONTHDAY=" . $rec->dayofmonth;
        }
        if (isset($rec->monthofyear)) {
            $rrule[] = "BYMONTH=" . $rec->monthofyear;
        }
        return implode(";", $rrule);
    }

    /**
     * Convert a iCAL VTodo to ActiveSync format
     * @param string $data
     * @param ContentParameters $contentparameters
     */
    private function _ParseVTodoToAS($data, $contentparameters) {
        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->_ParseVTodoToAS(): Parsing VTodo"));
        $truncsize = Utils::GetTruncSize($contentparameters->GetTruncation());

        $message = new SyncTask();
        $ical = new iCalComponent($data);

        $vtodos = $ical->GetComponents("VTODO");
        //Should only loop once
        foreach ($vtodos as $vtodo) {
            $message = $this->_ParseVTodoToSyncObject($vtodo, $message, $truncsize);
        }
        return $message;
    }

    /**
     * Parse 1 VEvent
     * @param ical_vtodo $vtodo
     * @param SyncAppointment(Exception) $message
     * @param int $truncsize
     */
    private function _ParseVTodoToSyncObject($vtodo, $message, $truncsize) {
        //Default
        $message->reminderset = "0";
        $message->importance = "1";
        $message->complete = "0";

        $properties = $vtodo->GetProperties();
        foreach ($properties as $property) {
            switch ($property->Name()) {
                case "SUMMARY":
                    $message->subject = $property->Value();
                    break;

                case "STATUS":
                    switch ($property->Value()) {
                        case "NEEDS-ACTION":
                        case "IN-PROCESS":
                            $message->complete = "0";
                            break;
                        case "COMPLETED":
                        case "CANCELLED":
                            $message->complete = "1";
                            break;
                    }
                    break;

                case "COMPLETED":
                    $message->datecompleted = TimezoneUtil::MakeUTCDate($property->Value());
                    break;

                case "DUE":
                    $message->utcduedate = TimezoneUtil::MakeUTCDate($property->Value());
                    break;

                case "PRIORITY":
                    $priority = $property->Value();
                    // MS-ASTASK: 0 = low, 1 = normal (default), 2 = high
                    // RFC5545: 0 = undefined, 1-4 = high, 5 = normal, 6-9 = low
                    //  or 0 = undefined, 1-3 = high, 4-6 = normal, 7-9 = low
                    if ($priority == 0 || $priority == 5) {
                        $message->importance = "1";
                    }
                    elseif ($priority > 0 && $priority < 5) {
                        $message->importance = "2";
                    }
                    elseif ($priority > 5 && $priority <= 9) {
                        $message->importance = "0";
                    }
                    break;

                case "RRULE":
                    $message->recurrence = $this->_ParseRecurrence($property->Value(), "vtodo");
                    break;

                case "CLASS":
                    switch ($property->Value()) {
                        case "PUBLIC":
                            $message->sensitivity = "0";
                            break;
                        case "PRIVATE":
                            $message->sensitivity = "2";
                            break;
                        case "CONFIDENTIAL":
                            $message->sensitivity = "3";
                            break;
                    }
                    break;

                case "DTSTART":
                    $message->utcstartdate = TimezoneUtil::MakeUTCDate($property->Value());
                    break;

                case "DESCRIPTION":
                    if (Request::GetProtocolVersion() >= 12.0) {
                        $message->asbody = new SyncBaseBody();

                        // the DESCRIPTION component is specified to be plain text (RFC5545), for HTML use X-ALT-DESC
                        $data = str_replace("\n", "\r\n", str_replace("\r", "", $property->Value()));

                        // truncate body, if requested
                        if (strlen($data) > $truncsize) {
                            $message->asbody->truncated = 1;
                            $data = Utils::Utf8_truncate($data, $truncsize);
                        }
                        else {
                            $message->asbody->truncated = 0;
                        }
                        $message->asbody->data = StringStreamWrapper::Open($data);
                        $message->asbody->estimatedDataSize = strlen($data);
                        unset($data);

                        // set body type accordingly
                        $message->asbody->type = SYNC_BODYPREFERENCE_PLAIN;
                        $message->nativebodytype = SYNC_BODYPREFERENCE_PLAIN;
                    }
                    else {
                        $body = $property->Value();
                        // truncate body, if requested
                        if(strlen($body) > $truncsize) {
                            $body = Utils::Utf8_truncate($body, $truncsize);
                            $message->bodytruncated = 1;
                        } else {
                            $message->bodytruncated = 0;
                        }
                        $body = str_replace("\n","\r\n", str_replace("\r","",$body));
                        $message->body = $body;
                    }
                    break;

                case "CATEGORIES":
                    $categories = $this->explodeUnescapedDelimiter(",", $property->Value());
                    if (!isset($message->categories)) {
                        $message->categories = $this->unescape($categories);
                    }
                    else {
                        foreach($categories as $category) {
                            $message->categories[] = $this->unescape($category);
                        }
                    }
                    break;
            }
        }

        if (isset($message->recurrence)) {
            $message->recurrence->start = $message->utcstartdate;
        }

        $valarm = current($vtodo->GetComponents("VALARM"));
        if ($valarm) {
            $properties = $valarm->GetProperties();
            foreach ($properties as $property) {
                if ($property->Name() == "TRIGGER") {
                    $parameters = $property->Parameters();
                    if (array_key_exists("VALUE", $parameters) && $parameters["VALUE"] == "DATE-TIME") {
                        $message->remindertime = TimezoneUtil::MakeUTCDate($property->Value());
                        $message->reminderset = "1";
                    }
                    elseif ((!array_key_exists("VALUE", $parameters) || $parameters["VALUE"] == "DURATION") && is_int($message->utcstartdate)) {
                        $val = str_replace("-", "", $property->Value());
                        $interval = new DateInterval($val);
                        $start = date_create("@" . $message->utcstartdate);
                        $message->remindertime = date_timestamp_get(date_sub($start, $interval));
                        $message->reminderset = "1";
                    }
                }
            }
        }
        return $message;
    }

    /**
     * Generate a VTODO from a SyncAppointment(Exception)
     * @param string $data
     * @param string $id
     * @return iCalComponent
     */
    private function _ParseASTaskToVTodo($data, $id) {
        $vtodo = new iCalComponent();
        $vtodo->SetType("VTODO");

        if (isset($data->body)) {
            $vtodo->AddProperty("DESCRIPTION", $data->body);
        }
        if (isset($data->asbody->data)) {
            if (isset($data->nativebodytype) && $data->nativebodytype == SYNC_BODYPREFERENCE_RTF) {
                $rtfparser = new z_RTF();
                $rtfparser->loadrtf(base64_decode(stream_get_contents($data->asbody->data)));
                $rtfparser->output("ascii");
                $rtfparser->parse();
                $vtodo->AddProperty("DESCRIPTION", $rtfparser->out);
            }
            else {
                $vtodo->AddProperty("DESCRIPTION", stream_get_contents($data->asbody->data));
            }
        }
        if (isset($data->complete)) {
            if ($data->complete == "0") {
                $vtodo->AddProperty("STATUS", "NEEDS-ACTION");
            }
            else {
                $vtodo->AddProperty("STATUS", "COMPLETED");
            }
        }
        if (isset($data->datecompleted)) {
            $vtodo->AddProperty("COMPLETED", gmdate("Ymd\THis\Z", $data->datecompleted));
        }
        if ($data->utcduedate) {
            $vtodo->AddProperty("DUE", gmdate("Ymd\THis\Z", $data->utcduedate));
        }
        if (isset($data->importance)) {
            switch ($data->importance) {
                case "0":
                    $vtodo->AddProperty("PRIORITY", 9);
                    break;
                case "1":
                    $vtodo->AddProperty("PRIORITY", 5);
                    break;
                case "2":
                    $vtodo->AddProperty("PRIORITY", 1);
                    break;
            }
        }
        else {
            $vtodo->AddProperty("PRIORITY", 0);
        }
        if (isset($data->recurrence)) {
            $vtodo->AddProperty("RRULE", $this->_GenerateRecurrence($data->recurrence, false));
        }
        if ($data->reminderset && $data->remindertime) {
            $valarm = new iCalComponent();
            $valarm->SetType("VALARM");
            $valarm->AddProperty("ACTION", "DISPLAY");
            $valarm->AddProperty("TRIGGER;VALUE=DATE-TIME", gmdate("Ymd\THis\Z", $data->remindertime));
            $vtodo->AddComponent($valarm);
        }
        if (isset($data->sensitivity)) {
            switch ($data->sensitivity) {
                case "0":
                    $vtodo->AddProperty("CLASS", "PUBLIC");
                    break;

                case "2":
                    $vtodo->AddProperty("CLASS", "PRIVATE");
                    break;

                case "3":
                    $vtodo->AddProperty("CLASS", "CONFIDENTIAL");
                    break;
            }
        }
        if (isset($data->utcstartdate)) {
            $vtodo->AddProperty("DTSTART", gmdate("Ymd\THis\Z", $data->utcstartdate));
        }
        if (isset($data->subject)) {
            $vtodo->AddProperty("SUMMARY", $data->subject);
        }
        if (isset($data->rtf)) {
            $rtfparser = new z_RTF();
            $rtfparser->loadrtf(base64_decode($data->rtf));
            $rtfparser->output("ascii");
            $rtfparser->parse();
            $vtodo->AddProperty("DESCRIPTION", $rtfparser->out);
        }
        if (isset($data->categories) && is_array($data->categories)) {
            $vtodo->AddProperty("CATEGORIES", implode(",", $this->escape($data->categories)));
        }

        return $vtodo;
    }

    private function _GetDateFromUTC($format, $date, $tz_str) {
        $timezone = $this->_GetTimezoneFromString($tz_str);
        $dt = date_create('@' . $date);
        date_timezone_set($dt, timezone_open($timezone));
        return date_format($dt, $format);
    }

    //This returns a timezone that matches the timezonestring.
    //We can't be sure this is the one you chose, as multiple timezones have same timezonestring
    private function _GetTimezoneFromString($tz_string) {
        // AS 16 clients don't send a timezone for all-day events
        if (empty($tz_string)) {
            return date_default_timezone_get();
        }
        //Get a list of all timezones
        $identifiers = DateTimeZone::listIdentifiers();
        //Try the default timezone first
        array_unshift($identifiers, date_default_timezone_get());
        foreach ($identifiers as $tz) {
            $str = $this->_GetTimezoneString($tz, false);
            if ($str == $tz_string) {
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->_GetTimezoneFromString(): Found timezone: '%s'.", $tz));
                return $tz;
            }
        }
        return date_default_timezone_get();
    }

    /**
     * Generate ActiveSync Timezone Packed String.
     * @param string $timezone
     * @param string $with_names
     * @throws Exception
     */
    private function _GetTimezoneString($timezone, $with_names = true) {
        // UTC needs special handling
        if ($timezone == "UTC")
            return base64_encode(pack('la64vvvvvvvvla64vvvvvvvvl', 0, '', 0, 0, 0, 0, 0, 0, 0, 0, 0, '', 0, 0, 0, 0, 0, 0, 0, 0, 0));
        try {
            //Generate a timezone string (PHP 5.3 needed for this)
            $timezone = new DateTimeZone($timezone);
            $trans = $timezone->getTransitions(date('U',strtotime(date('Y-01-01'))), date('U',strtotime(date('Y-12-31'))));
            $stdTime = null;
            $dstTime = null;
            if (count($trans) < 1) {
                throw new Exception();
            }
            if (count($trans) == 1) {
                $stdBias = $trans[0]['offset'] / -60;
                $stdName = $trans[0]['abbr'];
                $stdMonth = 0;
                $stdDay = 0;
                $stdWeek = 0;
                $stdHour = 0;
                $stdMinute = 0;
                $dstName = "";
                $dstMonth = 0;
                $dstDay = 0;
                $dstWeek = 0;
                $dstHour = 0;
                $dstMinute = 0;
                $dstBias = -60;
            }
            else {
                if ($trans[1]['isdst'] == 1) {
                    $dstTime = $trans[1];
                    $stdTime = $trans[2];
                }
                else {
                    $dstTime = $trans[2];
                    $stdTime = $trans[1];
                }
                $stdTimeO = new DateTime($stdTime['time']);
                $stdFirst = new DateTime(sprintf("first sun of %s %s", $stdTimeO->format('F'), $stdTimeO->format('Y')), timezone_open("UTC"));
                $stdBias = $stdTime['offset'] / -60;
                $stdName = $stdTime['abbr'];
                $stdYear = 0;
                $stdMonth = $stdTimeO->format('n');
                $stdWeek = floor(($stdTimeO->format("j")-$stdFirst->format("j"))/7)+1;
                $stdDay = $stdTimeO->format('w');
                $stdHour = $stdTimeO->format('H');
                $stdMinute = $stdTimeO->format('i');
                $stdTimeO->add(new DateInterval('P7D'));
                if ($stdTimeO->format('n') != $stdMonth) {
                    $stdWeek = 5;
                }
                $dstTimeO = new DateTime($dstTime['time']);
                $dstFirst = new DateTime(sprintf("first sun of %s %s", $dstTimeO->format('F'), $dstTimeO->format('Y')), timezone_open("UTC"));
                $dstName = $dstTime['abbr'];
                $dstYear = 0;
                $dstMonth = $dstTimeO->format('n');
                $dstWeek = floor(($dstTimeO->format("j")-$dstFirst->format("j"))/7)+1;
                $dstDay = $dstTimeO->format('w');
                $dstHour = $dstTimeO->format('H');
                $dstMinute = $dstTimeO->format('i');
                $dstTimeO->add(new DateInterval('P7D'));
                if ($dstTimeO->format('n') != $dstMonth) {
                    $dstWeek = 5;
                }
                $dstBias = ($dstTime['offset'] - $stdTime['offset']) / -60;
            }
            if ($with_names) {
                return base64_encode(pack('la64vvvvvvvvla64vvvvvvvvl', $stdBias, $stdName, 0, $stdMonth, $stdDay, $stdWeek, $stdHour, $stdMinute, 0, 0, 0, $dstName, 0, $dstMonth, $dstDay, $dstWeek, $dstHour, $dstMinute, 0, 0, $dstBias));
            }
            else {
                return base64_encode(pack('la64vvvvvvvvla64vvvvvvvvl', $stdBias, '', 0, $stdMonth, $stdDay, $stdWeek, $stdHour, $stdMinute, 0, 0, 0, '', 0, $dstMonth, $dstDay, $dstWeek, $dstHour, $dstMinute, 0, 0, $dstBias));
            }
        }
        catch (Exception $e) {
            // If invalid timezone is given, we return UTC
            return base64_encode(pack('la64vvvvvvvvla64vvvvvvvvl', 0, '', 0, 0, 0, 0, 0, 0, 0, 0, 0, '', 0, 0, 0, 0, 0, 0, 0, 0, 0));
        }
        return base64_encode(pack('la64vvvvvvvvla64vvvvvvvvl', 0, '', 0, 0, 0, 0, 0, 0, 0, 0, 0, '', 0, 0, 0, 0, 0, 0, 0, 0, 0));
    }

    private static $knownMSTZS = array(
        "-780/-60/0/0/0/0/0/0/0/0"=>"Pacific/Enderbury"
        ,"-720/-60/4/1/0/3/9/5/0/2"=>"Pacific/Auckland"
        ,"-660/-60/0/0/0/0/0/0/0/0"=>"Antarctica/Casey"
        ,"-600/-60/4/1/0/3/10/1/0/2"=>"Australia/Melbourne"
        ,"-600/-60/0/0/0/0/0/0/0/0"=>"Australia/Brisbane"
        ,"-570/-60/4/1/0/3/10/1/0/2"=>"Australia/Adelaide"
        ,"-570/-60/0/0/0/0/0/0/0/0"=>"Australia/Darwin"
        ,"-540/-60/0/0/0/0/0/0/0/0"=>"Asia/Chita"
        ,"-480/-60/0/0/0/0/0/0/0/0"=>"Asia/Brunei"
        ,"-420/-60/0/0/0/0/0/0/0/0"=>"Antarctica/Davis"
        ,"-390/-60/0/0/0/0/0/0/0/0"=>"Asia/Yangon"
        ,"-360/-60/0/0/0/0/0/0/0/0"=>"Antarctica/Vostok"
        ,"-345/-60/0/0/0/0/0/0/0/0"=>"Asia/Kathmandu"
        ,"-330/-60/0/0/0/0/0/0/0/0"=>"Asia/Colombo"
        ,"-300/-60/0/0/0/0/0/0/0/0"=>"Antarctica/Mawson"
        ,"-270/-60/0/0/0/0/0/0/0/0"=>"Asia/Kabul"
        ,"-210/-60/9/3/4/22/3/3/3/22"=>"Asia/Tehran"
        ,"-180/-60/0/0/0/0/0/0/0/0"=>"Africa/Addis_Ababa"
        ,"-120/-60/10/5/0/4/3/5/0/3"=>"Europe/Helsinki"
        ,"-120/-60/0/0/0/0/0/0/0/0"=>"Africa/Blantyre"
        ,"-60/-60/10/5/0/3/3/5/0/2"=>"Europe/Berlin"
        ,"-60/-60/10/4/0/3/3/5/0/2"=>"Europe/Berlin"
        ,"-60/-60/0/0/0/0/0/0/0/0"=>"Africa/Algiers"
        ,"0/-60/10/5/0/2/3/5/0/1"=>"Europe/Dublin"
        ,"0/-60/10/4/0/2/3/5/0/1"=>"Europe/Dublin"
        ,"0/-60/0/0/0/0/0/0/0/0"=>"Africa/Abidjan"
        ,"60/-60/0/0/0/0/0/0/0/0"=>"Atlantic/Cape_Verde"
        ,"180/-60/2/4/6/23/10/3/6/23"=>"America/Sao_Paulo"
        ,"180/-60/10/5/6/23/3/4/6/22"=>"America/Godthab"
        ,"180/-60/0/0/0/0/0/0/0/0"=>"America/Araguaina"
        ,"240/-60/11/1/0/2/3/2/0/2"=>"America/Barbados"
        ,"240/-60/0/0/0/0/0/0/0/0"=>"America/Anguilla"
        ,"270/-60/0/0/0/0/0/0/0/0"=>"America/Caracas"
        ,"300/-60/11/1/0/2/3/2/0/2"=>"America/New_York"
        ,"300/-60/0/0/0/0/0/0/0/0"=>"America/Atikokan"
        ,"360/-60/11/1/0/2/3/2/0/2"=>"America/Chicago"
        ,"360/-60/0/0/0/0/0/0/0/0"=>"America/Belize"
        ,"420/-60/10/5/0/2/4/1/0/2"=>"America/Chihuahua"
        ,"420/-60/11/1/0/2/3/2/0/2"=>"America/Denver"
        ,"420/-60/0/0/0/0/0/0/0/0"=>"America/Creston"
        ,"480/-60/11/1/0/2/3/2/0/2"=>"America/Los_Angeles"
        ,"540/-60/11/1/0/2/3/2/0/2"=>"America/Anchorage"
        ,"600/-60/0/0/0/0/0/0/0/0"=>"Pacific/Honolulu"
    );

    private static function normalizeMSTZName($name) {
        return trim(str_replace("\0", "", (string)$name));
    }

    /**
     * Prefer explicit Windows time zone names over offset-only matching.
     * Multiple regions share the same ActiveSync bias and DST signature.
     */
    private static function tzidFromWindowsName($name) {
        $name = self::normalizeMSTZName($name);
        if ($name !== "" && ($tzid = TimezoneUtil::GetPhpTimezoneFromWinTZName($name))) {
            ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->tzidFromMSTZ(): Found tzid from Windows timezone name '%s': '%s'.", $name, $tzid));
            return $tzid;
        }

        return null;
    }

    /**
     * Given the MS timezone find a matching tzid, for the year the event starts in.
     * @param string $mstz
     * @param string $eventstart
     * @return string
     */
    public static function tzidFromMSTZ($mstz, $eventstart){
        // 1. Check known MS time zones
        $mstz_parts = unpack("lbias/Z64tzname/vdstendyear/vdstendmonth/vdstendday/vdstendweek/vdstendhour/"
                                    ."vdstendminute/vdstendsecond/vdstendmillis/lstdbias/Z64tznamedst/vdststartyear/"
                                    ."vdststartmonth/vdststartday/vdststartweek/vdststarthour/vdststartminute/"
                                    ."vdststartsecond/vdststartmillis/ldstbias", base64_decode($mstz));

        if (($tzid = self::tzidFromWindowsName($mstz_parts['tzname']))) {
            return $tzid;
        }

        if (($tzid = self::tzidFromWindowsName($mstz_parts['tznamedst']))) {
            return $tzid;
        }

        $mstz = $mstz_parts['bias']
                    ."/".$mstz_parts['dstbias']
                    ."/".$mstz_parts['dstendmonth']
                    ."/".$mstz_parts['dstendweek']
                    ."/".$mstz_parts['dstendday']
                    ."/".$mstz_parts['dstendhour']
                    ."/".$mstz_parts['dststartmonth']
                    ."/".$mstz_parts['dststartweek']
                    ."/".$mstz_parts['dststartday']
                    ."/".$mstz_parts['dststarthour'];
        if (isset(self::$knownMSTZS[$mstz])) {
            $tzid = self::$knownMSTZS[$mstz];
            ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->tzidFromMSTZ(): Found tzid in known list: '%s'.", $tzid));
            return $tzid;
        }

        // 2. Loop all time zones to find a match on offset and transition date
        $year = date("Y", $eventstart);
        $offset_std = -($mstz_parts["bias"] * 60);
        $offset_dst = -(($mstz_parts["bias"] + $mstz_parts["dstbias"]) * 60);
        $dststart_timestamp = self::timestampFromMSTZ($mstz_parts, "dststart", $mstz_parts["bias"], $year);
        $dstend_timestamp = self::timestampFromMSTZ($mstz_parts, "dstend", $mstz_parts["bias"] + $mstz_parts["dstbias"], $year);

        $tzids = DateTimeZone::listIdentifiers();
        foreach ($tzids as $tzid) {
            $timezone = new DateTimeZone($tzid);
            $transitions = $timezone->getTransitions(date("U", strtotime($year."0101T000000Z")), date("U", strtotime($year."1231T235959Z")));

            $tno = count($transitions);
            if ($tno == 1 && $dststart_timestamp == 0) {
                if ($transitions[0]['offset'] == $offset_std) {
                    ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->tzidFromMSTZ(): Found tzid: '%s'.", $tzid));
                    ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->tzidFromMSTZ(): Add tzid to knownMSTZS array for better performance: '%s'.", ',"'.$mstz.'"=>"'.$tzid.'"'));
                    return $tzid;
                }
            }
            else if (($tno == 3 || $tno == 5) && $dststart_timestamp != 0) {
                if ($dststart_timestamp < $dstend_timestamp) {
                    if(
                        $transitions[1]['isdst'] == 1 &&
                        $transitions[1]['ts'] == $dststart_timestamp &&
                        $transitions[1]['offset'] == $offset_dst &&
                        $transitions[2]['isdst'] == 0 &&
                        $transitions[2]['ts'] == $dstend_timestamp &&
                        $transitions[2]['offset'] == $offset_std)
                    {
                        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->tzidFromMSTZ(): Found tzid: '%s'.", $tzid));
                        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->tzidFromMSTZ(): Add tzid to knownMSTZS array for better performance: '%s'.", ',"'.$mstz.'"=>"'.$tzid.'"'));
                        return $tzid;
                    }
                }
                else {
                    if (
                        $transitions[1]['isdst'] == 0 &&
                        $transitions[1]['ts'] == $dstend_timestamp &&
                        $transitions[1]['offset'] == $offset_std &&
                        $transitions[2]['isdst'] == 1 &&
                        $transitions[2]['ts'] == $dststart_timestamp &&
                        $transitions[2]['offset'] == $offset_dst)
                    {
                        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->tzidFromMSTZ(): Found tzid: '%s'.", $tzid));
                        ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV->tzidFromMSTZ(): Add tzid to knownMSTZS array for better performance: '%s'.", ',"'.$mstz.'"=>"'.$tzid.'"'));
                        return $tzid;
                    }
                }
            }
        }

        // 3. Give up, use Zulu
        ZLog::Write(LOGLEVEL_WARN, sprintf("BackendCalDAV->tzidFromMSTZ(): Failed to find tzid, defaulting to UTC. MS time zone: '%s'.", join('/', $mstz_parts)));
        return null;
    }

    /*
     * Calculate a unix timestamp for DST or STD start times in the MS time zone.
     * @param array $mstz_parts
     * @param string $prefix
     * @param integer $bias
     * @param string $year
     * @return integer
     */
    private static function timestampFromMSTZ($mstz_parts, $prefix, $bias, $year){
        if($mstz_parts[$prefix."month"] == 0){return 0;} // If month is empty, there is no transition

        $month = $mstz_parts[$prefix."month"];
        $weeks = array('', 'first', 'second', 'third', 'fourth', 'last');
        $week = $weeks[$mstz_parts[$prefix."week"]];
        $days = array('Sunday', 'Monday', 'Tuesday', 'Wednesday','Thursday','Friday', 'Saturday');
        $day = $days[$mstz_parts[$prefix."day"]];

        $second = $mstz_parts[$prefix."hour"] * 3600 + $mstz_parts[$prefix."minute"] * 60 + $mstz_parts[$prefix."second"] + $bias * 60;

        return date("U", strtotime("$week $day of $year-$month Z") + $second);
    }

    /*
     * Calculate a DAV datetime field with timezone
     * @param int $timestamp
     * @param string $tzid
     * @return string
     */
    private static function DAVDateTimeInTimezone($timestamp, $tzid) {
        $dt = new DateTime('@'.$timestamp);
        $dt->setTimeZone(new DateTimeZone($tzid));
        return $tzid == 'Z' ? $dt->format('Ymd\THis\Z') : $dt->format('Ymd\THis');
    }

    /**
     * Convert the offset provided by php to what ical uses in VTIMEZONE.
     * @param integer $phpoffset
     * @return string
     */
    private static function phpOffsetToIcalOffset($phpoffset) {
        $prefix = $phpoffset < 0 ? "-" : "+";
        $offset = abs($phpoffset);
        $hours = floor($offset / 3600);
        return sprintf("$prefix%'.02d%'.02d", $hours, ($offset - ($hours * 3600)) / 60);
    }

    /**
     * Escape string according to RFC5545 (3.3.11. TEXT)
     * @param string|array  $data           string or array of strings to be escaped
     * @access private
     * @return string|array
     */
    private function escape($data) {
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = $this->escape($value);
            }
            return $data;
        }

        $data = str_replace(array('\\', ';', ',', "\n", "\N", "\r"), array('\\\\', '\\;', '\\,', '\\n', '\\n'), $data);
        return $data;
    }

    /**
     * Un-escape string according to RFC5545 (3.3.11. TEXT)
     * @param string        $data           string to be un-escaped
     * @access private
     * @return string
     */
    private function unescape($data) {
        $data = str_replace(array('\\\\', '\\;', '\\,', '\\n','\\N'),array('\\', ';', ',', "\n", "\n"),$data);
        return $data;
    }

    /**
     * Explode string only on unescaped delimiter, this function does not regard quoted parts
     * @param string        $delimiter      delimiter
     * @param string        $data           string to be exploded
     * @access private
     * @return array
     */
    private function explodeUnescapedDelimiter($delimiter, $data, $escapeCharacter = '\\') {
        $length = strlen($data);
        $escaped = false;
        $result = array();
        $temp = '';

        for ($position = 0; $position < $length; $position++) {
            // use boolean switching to detect escaped delimiters
            if ($data[$position] == $escapeCharacter) {
                $escaped = !$escaped;
            }
            elseif ($escaped == false && $data[$position] == $delimiter) {
                // only add non empty strings to result
                if (strlen($temp) > 0) {
                    $result[] = $temp;
                }
                $temp = '';
                continue;
            }
            else {
                $escaped = false;
            }

            $temp .= $data[$position];
        }

        //append last part if available
        if (strlen($temp) > 0) {
            $result[] = $temp;
        }

        return $result;
    }
    
    /**
     * Filter discovered calendar urls, by inclusion or exclusion.
     * The default is to always include the calendar collection, unless either include or exclude is uncommented and configured.
     * The calendar collection is included, either when the include filter is not configured, or when the include filter matches.
     * The calendar collection is excluded, when the exclude filter is configured and it matches. Exclude always wins over include.
     * The defined constants can either be a string or an array of multiple strings, to provide multiple filters.
     */
    private function GetFolderIsIncluded($url) {
        // Exist and retain original behaviour.
        if ((defined('CALDAV_PATH_INCLUDE') == false) && (defined('CALDAV_PATH_EXCLUDE') == false)) {
            return true;
        }
        if ($url === null) {
            return true;
        }

        // Convert to array.
        $includes = array();
        if (defined('CALDAV_PATH_INCLUDE') == true) {
            if (is_array(CALDAV_PATH_INCLUDE) == true) {
                $includes = CALDAV_PATH_INCLUDE;
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV::GetFolderIsIncluded() Include filter is an array with %s elements", count($includes)));
            } else if (CALDAV_PATH_INCLUDE !== '') {
                $includes = array(CALDAV_PATH_INCLUDE);
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV::GetFolderIsIncluded() Include filter is a string '%s'", CALDAV_PATH_INCLUDE));
            }
        }

        $excludes = array();
        if (defined('CALDAV_PATH_EXCLUDE') == true) {
            if (is_array(CALDAV_PATH_EXCLUDE) == true) {
                $excludes = CALDAV_PATH_EXCLUDE;
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV::GetFolderIsIncluded() Exclude filter is an array with %s elements", count($excludes)));
            } else if (CALDAV_PATH_EXCLUDE !== '') {
                $excludes = array(CALDAV_PATH_EXCLUDE);
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV::GetFolderIsIncluded() Exclude filter is a string '%s'", CALDAV_PATH_EXCLUDE));
            }
        }

        // Test for matches.
        $foundOneInclude = (count($includes) == 0);
        foreach ($includes as $include) {
            if (fnmatch($include, $url) == true) {
                $foundOneInclude = true;
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV::GetFolderIsIncluded() Include filter '%s' matches '%s'", $include, $url));
                break;
            }
        }

        $foundNoExcludes = (count($excludes) == 0);
        $foundOneExclude = false;
        foreach ($excludes as $exclude) {
            if (fnmatch($exclude, $url) == true) {
                $foundOneExclude = true;
                ZLog::Write(LOGLEVEL_DEBUG, sprintf("BackendCalDAV::GetFolderIsIncluded() Exclude filter '%s' matches '%s'", $exclude, $url));
                break;
            }
        }
        $foundNoExcludes = ($foundOneExclude == false);

        return (($foundOneInclude == true) && ($foundNoExcludes == true));
    } // GetFolderIsIncluded
    
};

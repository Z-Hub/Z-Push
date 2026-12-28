<?php
/***********************************************
* File      :   streamer.php
* Project   :   Z-Push
* Descr     :   This file handles streaming of
*               WBXML SyncObjects. It must be
*               subclassed so the internals of
*               the object can be specified via
*               $mapping. Basically we set/read
*               the object variables of the
*               subclass according to the mappings
*
* Created   :   01.10.2007
*
* Copyright 2007 - 2016 Zarafa Deutschland GmbH
* Copyright 2020 - 2022 grommunio GmbH
* Copyright 2024 - 2026 Mat Wilson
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

class Streamer implements Serializable {
    const STREAMER_VAR = 1;
    const STREAMER_ARRAY = 2;
    const STREAMER_TYPE = 3;
    const STREAMER_PROP = 4;
    const STREAMER_RONOTIFY = 5;
    const STREAMER_VALUEMAP = 20;
    const STREAMER_TYPE_DATE = 1;
    const STREAMER_TYPE_HEX = 2;
    const STREAMER_TYPE_DATE_DASHES = 3;
    const STREAMER_TYPE_STREAM = 4; // deprecated
    const STREAMER_TYPE_IGNORE = 5;
    const STREAMER_TYPE_SEND_EMPTY = 6;
    const STREAMER_TYPE_NO_CONTAINER = 7;
    const STREAMER_TYPE_COMMA_SEPARATED = 8;
    const STREAMER_TYPE_SEMICOLON_SEPARATED = 9;
    const STREAMER_TYPE_MULTIPART = 10;
    const STREAMER_TYPE_STREAM_ASBASE64 = 11;
    const STREAMER_TYPE_STREAM_ASPLAIN = 12;
    const STREAMER_PRIVATE = 13;
    const STRIP_PRIVATE_DATA = 1;
    const STRIP_PRIVATE_SUBSTITUTE = 'Private';

    protected $mapping;
    public $flags;
    public $content;

    // variables of the elements received by Decode(), even if they were empty
    protected $decodedVars = array();

    /**
     * Constructor
     *
     * @param array     $mapping            internal mapping of variables
     * @access public
     */
    function __construct($mapping) {
        $this->mapping = $mapping;
        $this->flags = false;
    }


    /**
     * Return the streamer mapping for this object
     *
     * @access public
     */
    public function GetMapping() {
        return $this->mapping;
    }


    /**
     * Decodes the WBXML from a WBXMLdecoder until we reach the same depth level of WBXML.
     * This means that if there are multiple objects at this level, then only the first is
     * decoded SubOjects are auto-instantiated and decoded using the same functionality
     *
     * @param WBXMLDecoder  $decoder
     *
     * @access public
     */
    public function Decode(&$decoder) {
        WBXMLDecoder::ResetInWhile("decodeMain");
        while(WBXMLDecoder::InWhile("decodeMain")) {
            $entity = $decoder->getElement();

            if($entity[EN_TYPE] == EN_TYPE_STARTTAG) {
                // remember which elements were sent, empty ones included
                if (isset($this->mapping[$entity[EN_TAG]])) {
                    $this->decodedVars[$this->mapping[$entity[EN_TAG]][self::STREAMER_VAR]] = true;
                }

                if(! ($entity[EN_FLAGS] & EN_FLAGS_CONTENT)) {
                    $map = $this->mapping[$entity[EN_TAG]];
                    if (isset($map[self::STREAMER_ARRAY])) {
                        $this->{$map[self::STREAMER_VAR]} = array();
                    }
                    else if (isset($map[self::STREAMER_PROP]) && $map[self::STREAMER_PROP] == self::STREAMER_TYPE_SEND_EMPTY) {
                        $this->{$map[self::STREAMER_VAR]} = "1";
                    }
                    else if(!isset($map[self::STREAMER_TYPE])) {
                        $this->{$map[self::STREAMER_VAR]} = "";
                    }
                    else if ($map[self::STREAMER_TYPE] == self::STREAMER_TYPE_DATE || $map[self::STREAMER_TYPE] == self::STREAMER_TYPE_DATE_DASHES ) {
                        $this->{$map[self::STREAMER_VAR]} = "";
                    }
                    continue;
                }
                // Found a start tag
                if(!isset($this->mapping[$entity[EN_TAG]])) {
                    // This tag shouldn't be here, abort
                    ZLog::Write(LOGLEVEL_WBXMLSTACK, sprintf("Tag '%s' unexpected in type XML type '%s'", $entity[EN_TAG], get_class($this)));
                    return false;
                }
                else {
                    $map = $this->mapping[$entity[EN_TAG]];

                    // Handle an array
                    if(isset($map[self::STREAMER_ARRAY])) {
                        WBXMLDecoder::ResetInWhile("decodeArray");
                        while(WBXMLDecoder::InWhile("decodeArray")) {
                            $streamertype = false;
                            //do not get start tag for an array without a container
                            if (!(isset($map[self::STREAMER_PROP]) && $map[self::STREAMER_PROP] == self::STREAMER_TYPE_NO_CONTAINER)) {
                                // are there multiple possibilities for element encapsulation tags?
                                if (is_array($map[self::STREAMER_ARRAY])) {
                                    $encapTagsTypes = $map[self::STREAMER_ARRAY];
                                }
                                else {
                                    // set $streamertype to null if the element is a single string (e.g. category)
                                    $encapTagsTypes = [$map[self::STREAMER_ARRAY] => isset($map[self::STREAMER_TYPE]) ? $map[self::STREAMER_TYPE] : null];
                                }
                                // Identify the used tag
                                $streamertype = false;
                                foreach ($encapTagsTypes as $tag => $type) {
                                    if ($decoder->getElementStartTag($tag)) {
                                        $streamertype = $type;
                                    }
                                }
                                if ($streamertype === false) {
                                    break;
                                }
                            }
                            if ($streamertype) {
                                $decoded = new $streamertype();

                                $decoded->Decode($decoder);
                            }
                            else {
                                $decoded = $decoder->getElementContent();
                            }

                            if(!isset($this->{$map[self::STREAMER_VAR]}))
                                $this->{$map[self::STREAMER_VAR]} = array($decoded);
                            else
                                array_push($this->{$map[self::STREAMER_VAR]}, $decoded);

                            if(!$decoder->getElementEndTag()) //end tag of a container element
                                return false;

                            if (isset($map[self::STREAMER_PROP]) && $map[self::STREAMER_PROP] == self::STREAMER_TYPE_NO_CONTAINER) {
                                $e = $decoder->peek();
                                //go back to the initial while if another block of no container elements is found
                                if ($e[EN_TYPE] == EN_TYPE_STARTTAG) {
                                    continue 2;
                                }
                                //break on end tag because no container elements block end is reached
                                if ($e[EN_TYPE] == EN_TYPE_ENDTAG)
                                    break;
                                if (empty($e))
                                    break;
                            }
                        }
                        //do not get end tag for an array without a container
                        if (!(isset($map[self::STREAMER_PROP]) && $map[self::STREAMER_PROP] == self::STREAMER_TYPE_NO_CONTAINER)) {
                            if(!$decoder->getElementEndTag()) //end tag of container
                                return false;
                        }
                    }
                    else { // Handle single value
                        if(isset($map[self::STREAMER_TYPE])) {
                            // Complex type, decode recursively
                            if($map[self::STREAMER_TYPE] == self::STREAMER_TYPE_DATE || $map[self::STREAMER_TYPE] == self::STREAMER_TYPE_DATE_DASHES) {
                                $decoded = Utils::parseDate($decoder->getElementContent());
                                if(!$decoder->getElementEndTag())
                                    return false;
                            }
                            else if($map[self::STREAMER_TYPE] == self::STREAMER_TYPE_HEX) {
                                $decoded = hex2bin($decoder->getElementContent());
                                if(!$decoder->getElementEndTag())
                                    return false;
                            }
                            // explode comma or semicolon strings into arrays
                            else if($map[self::STREAMER_TYPE] == self::STREAMER_TYPE_COMMA_SEPARATED || $map[self::STREAMER_TYPE] == self::STREAMER_TYPE_SEMICOLON_SEPARATED) {
                                $glue = ($map[self::STREAMER_TYPE] == self::STREAMER_TYPE_COMMA_SEPARATED)?", ":"; ";
                                $decoded = explode($glue, $decoder->getElementContent());
                                if(!$decoder->getElementEndTag())
                                    return false;
                            }
                            else if($map[self::STREAMER_TYPE] == self::STREAMER_TYPE_STREAM_ASPLAIN) {
                                $decoded = StringStreamWrapper::Open($decoder->getElementContent());
                                if(!$decoder->getElementEndTag())
                                    return false;
                            }
                            else {
                                $subdecoder = new $map[self::STREAMER_TYPE]();
                                if($subdecoder->Decode($decoder) === false)
                                    return false;

                                $decoded = $subdecoder;

                                if(!$decoder->getElementEndTag()) {
                                    ZLog::Write(LOGLEVEL_WBXMLSTACK, sprintf("No end tag for '%s'", $entity[EN_TAG]));
                                    return false;
                                }
                            }
                        }
                        else {
                            // Simple type, just get content
                            $decoded = $decoder->getElementContent();

                            if($decoded === false) {
                                // the tag is declared to have content, but no content is available.
                                // set an empty content
                                $decoded = "";
                            }

                            if(!$decoder->getElementEndTag()) {
                                ZLog::Write(LOGLEVEL_WBXMLSTACK, sprintf("Unable to get end tag for '%s'", $entity[EN_TAG]));
                                return false;
                            }
                        }
                        // $decoded now contains data object (or string)
                        $this->{$map[self::STREAMER_VAR]} = $decoded;
                    }
                }
            }
            else if($entity[EN_TYPE] == EN_TYPE_ENDTAG) {
                $decoder->ungetElement($entity);
                break;
            }
            else {
                ZLog::Write(LOGLEVEL_WBXMLSTACK, "Unexpected content in type");
                break;
            }
        }
    }

    /**
     * Encodes this object and any subobjects - output is ordered according to mapping
     *
     * @param WBXMLEncoder  $encoder
     *
     * @access public
     */
    public function Encode(&$encoder) {
        // A return value if anything was streamed. We need for empty tags.
        $streamed = false;
        foreach($this->mapping as $tag => $map) {
            if(isset($this->{$map[self::STREAMER_VAR]})) {
                // Variable is available
                if(is_object($this->{$map[self::STREAMER_VAR]})) {
                    // Subobjects can do their own encoding
                    if ($this->{$map[self::STREAMER_VAR]} instanceof Streamer) {
                        $encoder->startTag($tag);
                        $res = $this->{$map[self::STREAMER_VAR]}->Encode($encoder);
                        $encoder->endTag();
                        // nothing was streamed in previous encode but it should be streamed empty anyway
                        if (!$res && isset($map[self::STREAMER_PROP]) && $map[self::STREAMER_PROP] == self::STREAMER_TYPE_SEND_EMPTY)
                            $encoder->startTag($tag, false, true);
                    }
                    else
                        ZLog::Write(LOGLEVEL_ERROR, sprintf("Streamer->Encode(): parameter '%s' of object %s is not of type Streamer", $map[self::STREAMER_VAR], get_class($this)));
                }
                // Array of objects
                else if(isset($map[self::STREAMER_ARRAY])) {
                    if (empty($this->{$map[self::STREAMER_VAR]}) && isset($map[self::STREAMER_PROP]) && $map[self::STREAMER_PROP] == self::STREAMER_TYPE_SEND_EMPTY) {
                        $encoder->startTag($tag, false, true);
                    }
                    else {
                        // Outputs array container (eg Attachments)
                        // Do not output start and end tag when type is STREAMER_TYPE_NO_CONTAINER
                        if (!isset($map[self::STREAMER_PROP]) || $map[self::STREAMER_PROP] != self::STREAMER_TYPE_NO_CONTAINER)
                            $encoder->startTag($tag);

                        foreach ($this->{$map[self::STREAMER_VAR]} as $element) {
                            if(is_object($element)) {
                                // find corresponding encapsulation tag for element
                                if (!is_array($map[self::STREAMER_ARRAY])) {
                                    $eltag = $map[self::STREAMER_ARRAY];
                                }
                                else {
                                    $eltag = array_search(get_class($element), $map[self::STREAMER_ARRAY]);
                                }
                                $encoder->startTag($eltag); // Outputs object container (eg Attachment)
                                $element->Encode($encoder);
                                $encoder->endTag();
                            }
                            else {
                                // Do not output empty items. Not sure if we should output an empty tag with $encoder->startTag($map[self::STREAMER_ARRAY], false, true);
                                // PHP 8+: strlen() only accepts strings. Skip non-scalars instead of a TypeError.
                                // The backend should parse these to strings before they reach Encode().
                                if (!is_scalar($element)) {
                                    ZLog::Write(LOGLEVEL_WARN, sprintf("Streamer->Encode(): skipping non-scalar array element on %s; the backend should parse this to a string before encoding", get_class($this)));
                                }
                                else if (strlen((string)$element) > 0) {
                                    $encoder->startTag($map[self::STREAMER_ARRAY]);
                                    $encoder->content($element);
                                    $encoder->endTag();
                                    $streamed = true;
                                }
                            }
                        }

                        if  (!isset($map[self::STREAMER_PROP]) || $map[self::STREAMER_PROP] != self::STREAMER_TYPE_NO_CONTAINER)
                            $encoder->endTag();
                    }
                }
                else {
                    if(isset($map[self::STREAMER_TYPE]) && $map[self::STREAMER_TYPE] == self::STREAMER_TYPE_IGNORE) {
                        continue;
                    }

                    if ($encoder->getMultipart() && isset($map[self::STREAMER_PROP]) && $map[self::STREAMER_PROP] == self::STREAMER_TYPE_MULTIPART) {
                        $encoder->addBodypartStream($this->{$map[self::STREAMER_VAR]});
                        $encoder->startTag(SYNC_ITEMOPERATIONS_PART);
                        $encoder->content($encoder->getBodypartsCount());
                        $encoder->endTag();
                        continue;
                    }

                    // Simple type
                    // PHP 8+: strlen() no longer accepts arrays (TypeError). Treat non-scalars as empty
                    // and cast scalars so empty checks match PHP 7 coercion behaviour.
                    // The backend should parse these to strings before they reach Encode().
                    $propertyValue = $this->{$map[self::STREAMER_VAR]};
                    if (!isset($map[self::STREAMER_TYPE]) && (!is_scalar($propertyValue) || strlen((string)$propertyValue) == 0)) {
                        if (!is_scalar($propertyValue)) {
                            ZLog::Write(LOGLEVEL_WARN, sprintf("Streamer->Encode(): skipping non-scalar property '%s' on %s; the backend should parse this to a string before encoding", $map[self::STREAMER_VAR], get_class($this)));
                        }
                        // send empty tags
                        if (isset($map[self::STREAMER_PROP]) && $map[self::STREAMER_PROP] == self::STREAMER_TYPE_SEND_EMPTY)
                            $encoder->startTag($tag, false, true);

                        // Do not output empty items. See above: $encoder->startTag($tag, false, true);
                        continue;
                    } else
                        $encoder->startTag($tag);

                    if(isset($map[self::STREAMER_TYPE]) && ($map[self::STREAMER_TYPE] == self::STREAMER_TYPE_DATE || $map[self::STREAMER_TYPE] == self::STREAMER_TYPE_DATE_DASHES)) {
                        if($this->{$map[self::STREAMER_VAR]} != 0) // don't output 1-1-1970
                            $encoder->content($this->formatDate($this->{$map[self::STREAMER_VAR]}, $map[self::STREAMER_TYPE]));
                    }
                    else if(isset($map[self::STREAMER_TYPE]) && $map[self::STREAMER_TYPE] == self::STREAMER_TYPE_HEX) {
                        $encoder->content(strtoupper(bin2hex($this->{$map[self::STREAMER_VAR]})));
                    }
                    else if(isset($map[self::STREAMER_TYPE]) && $map[self::STREAMER_TYPE] == self::STREAMER_TYPE_STREAM_ASPLAIN) {
                        $encoder->contentStream($this->{$map[self::STREAMER_VAR]}, false);
                    }
                    else if(isset($map[self::STREAMER_TYPE]) && ($map[self::STREAMER_TYPE] == self::STREAMER_TYPE_STREAM_ASBASE64 || $map[self::STREAMER_TYPE] == self::STREAMER_TYPE_STREAM)) {
                        $encoder->contentStream($this->{$map[self::STREAMER_VAR]}, true);
                    }
                    // implode comma or semicolon arrays into a string
                    else if(isset($map[self::STREAMER_TYPE]) && is_array($this->{$map[self::STREAMER_VAR]}) &&
                        ($map[self::STREAMER_TYPE] == self::STREAMER_TYPE_COMMA_SEPARATED || $map[self::STREAMER_TYPE] == self::STREAMER_TYPE_SEMICOLON_SEPARATED)) {
                        $glue = ($map[self::STREAMER_TYPE] == self::STREAMER_TYPE_COMMA_SEPARATED)?", ":"; ";
                        $encoder->content(implode($glue, $this->{$map[self::STREAMER_VAR]}));
                    }
                    else {
                        $encoder->content($this->{$map[self::STREAMER_VAR]});
                    }
                    $encoder->endTag();
                    $streamed = true;
                }
            }
        }
        // Output our own content
        if(isset($this->content))
            $encoder->content($this->content);

        return $streamed;
    }

    /**
     * Removes not necessary data from the object
     *
     * @access public
     * @return boolean
     */
    public function StripData($flags = 0) {
        foreach ($this->mapping as $k=>$v) {
            if (isset($this->{$v[self::STREAMER_VAR]})) {
                if (is_object($this->{$v[self::STREAMER_VAR]}) && method_exists($this->{$v[self::STREAMER_VAR]}, "StripData") ) {
                    $this->{$v[self::STREAMER_VAR]}->StripData($flags);
                }
                else if (isset($v[self::STREAMER_ARRAY]) && !empty($this->{$v[self::STREAMER_VAR]})) {
                    foreach ($this->{$v[self::STREAMER_VAR]} as $element) {
                        if (is_object($element) && method_exists($element, "StripData") ) {
                            $element->StripData($flags);
                        }
                        elseif ($flags === Streamer::STRIP_PRIVATE_DATA && isset($v[self::STREAMER_PRIVATE])) {
                            if ($v[self::STREAMER_PRIVATE] !== true) {
                                $this->{$v[self::STREAMER_VAR]} = $v[self::STREAMER_PRIVATE];
                            }
                            else {
                                unset($this->{$v[self::STREAMER_VAR]});
                            }
                        }
                    }
                }
                elseif ($flags === Streamer::STRIP_PRIVATE_DATA && isset($v[self::STREAMER_PRIVATE])) {
                    if ($v[self::STREAMER_PRIVATE] !== true) {
                        $this->{$v[self::STREAMER_VAR]} = $v[self::STREAMER_PRIVATE];
                    }
                    else {
                        unset($this->{$v[self::STREAMER_VAR]});
                    }
                }
            }
        }
        if ($flags === 0) {
            unset($this->mapping);
        }

        return true;
    }

    /**
     * Method to serialize a Streamer and respective SyncObject
     *
     * @access public
     * @return array
     */
    public function serialize() : ?string {
        $values = array();
        foreach ($this->mapping as $k=>$v) {
            if (isset($this->{$v[self::STREAMER_VAR]}))
                $values[$v[self::STREAMER_VAR]] = serialize($this->{$v[self::STREAMER_VAR]});
        }

        return serialize($values);
    }

    /**
     * Method to unserialize a Streamer and respective SyncObject
     *
     * @access public
     * @return array
     */
    public function unserialize($data) : bool {
        $this->__construct();
        $values = unserialize($data);
        foreach ($values as $k=>$v)
            $this->$k = unserialize($v);

        return true;
    }

    /**
     * Returns SyncObject's streamer variable names.
     *
     * @access public
     * @return multitype:array
     */
    public function GetStreamerVars() {
        $streamerVars = array();
        foreach ($this->mapping as $v) {
            $streamerVars[] = $v[self::STREAMER_VAR];
        }
        return $streamerVars;
    }

    /**----------------------------------------------------------------------------------------------------------
     * Private methods for conversion
     */

    /**
     * Formats a timestamp
     * Oh yeah, this is beautiful. Exchange outputs date fields differently in calendar items
     * and emails. We could just always send one or the other, but unfortunately nokia's 'Mail for
     *  exchange' depends on this quirk. So we have to send a different date type depending on where
     * it's used. Sigh.
     *
     * @param long  $ts
     * @param int   $type
     *
     * @access private
     * @return string
     */
    private function formatDate($ts, $type) {
        if ('' === $ts) {
            return $ts;
        }
      
        if($type == self::STREAMER_TYPE_DATE)
            return Utils::FormatDateUtc($ts,"yyyyMMdd'T'HHmmSS'Z'");
        else if($type == self::STREAMER_TYPE_DATE_DASHES)
            return Utils::FormatDateUtc($ts,"yyyy-MM-dd'T'HH:mm:SS'.000Z'");
    }
}

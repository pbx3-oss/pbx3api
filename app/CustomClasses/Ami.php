<?php

/**
 * This package is capable of interfacing with the open source Asterisk PBX via 
 * its built in Manager API.  This will allow you to execute manager commands
 * for administration and maintenance of the server.
 * 
 * Copyright (c) 2008, Doug Bromley <doug.bromley@gmail.com>
 * All rights reserved.
 *
 * Redistribution and use in source and binary forms, with or without modification,
 * are permitted provided that the following conditions are met:
 * - Redistributions of source code must retain the above copyright notice, 
 *   this list of conditions and the following disclaimer.
 * - Redistributions in binary form must reproduce the above copyright notice, 
 *   this list of conditions and the following disclaimer in the documentation 
 *   and/or other materials provided with the distribution.
 * - Neither the name of the author nor the names of its 
 *   contributors may be used to endorse or promote products derived from 
 *   this software without specific prior written permission.

 * THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" 
 * AND ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, 
 * THE IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR 
 * PURPOSE ARE DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT OWNER OR 
 * CONTRIBUTORS BE LIABLE FOR ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, 
 * EXEMPLARY, OR CONSEQUENTIAL DAMAGES (INCLUDING, BUT NOT LIMITED TO, 
 * PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES; LOSS OF USE, DATA, OR PROFITS; 
 * OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY OF LIABILITY, 
 * WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING NEGLIGENCE 
 * OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE, 
 * EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.
 *
 * PHP version 5
 *
 * @category  Net
 * @package   Net_AsteriskManager
 * @author    Doug Bromley <doug.bromley@gmail.com>
 * @copyright 2008 Doug Bromley
 * @license   http://www.debian.org/misc/bsd.license New BSD License
 * @link      http://pear.php.net/pepr/pepr-proposal-show.php?id=543
 */

/*
 * Asterisk database functions added by coco, May 2012
 */ 

/*
 * PEAR dependencies removed 
 * modified to run under Laravel
 * Coco May 2020
 */

/**
 * Class for accessing the Asterisk Manager interface 
 * {@link http://www.voip-info.org/wiki/view/Asterisk+manager+API}
 * 
 * @category Net
 * @package  Net_AsteriskManager
 * @author   Doug Bromley <doug.bromley@gmail.com>
 * @license  http://www.debian.org/misc/bsd.license New BSD License
 * @link     http://pear.php.net/pepr/pepr-proposal-show.php?id=543
 */

namespace App\CustomClasses;
use Illuminate\Support\Facades\Log;


class Ami
{
    /**
     * The Asterisk server which will recieve the manager commands 
     * @access public
     * @var string
     */
    public $server = '127.0.0.1';

    /**
     * The port to use when connecting to the Asterisk server
     * @access public
     * @var integer
     */
    public $port = 5038;

    /**
     * The opened socket to the Asterisk server
     * @access private 
     * @var object
     */
    private $_socket;

    /**
     * Class constructor
     * 
     * @param array $params Array of the parameters used to connect to the server
     * <code>
     * array(
     *       'server' => '127.0.0.1'    // The server to connect to
     *       'port' => '5038',          // Port of manager API
     *       'auto_connect' => true     // Autoconnect on construction?
     *      );
     * </code>
     * 
     * @uses AsteriskManager::$server
     * @uses AsteriskManager::$port
     * @uses AsteriskManager::$_socket
     */
    public function __construct($params = array())
    {
        if (!isset($params['server'])) {
            Response::make(['message' => 'No Asterisk Server address in AMI params'],503)->send();
        }
        $this->server = $params['server'];

        if (isset($params['port'])) {
            $this->port = $params['port'];
        }

        if (isset($params['auto_connect'])) {
            if ($params['auto_connect']) {
                $this->connect();
            }
        }
    }

    /**
     * Private method for checking there is a socket open to the Asterisk
     * server.
     * 
     * @return null
     */
    private function _checkSocket()
    {
        if (!$this->_socket) {
           Response::make(['message' => 'Could not get socket'],503)->send();
        }
    }

    /**
     * Consolidated method for sending the given command to the server and returning
     * its reponse. Any failure in writing or reading will raise an exception.
     * 
     * @param string $command The command to send
     * @param $terminationString - if supplied, and we find it in the result, quit reading now and don't wait for the timeout
     *
     * @return string
     */
    private function _sendCommand($command, $terminationString = null, $stripTerminator = true)
    {
        if (!fwrite($this->_socket, $command)) {
            Response::make(['message' => "Asterisk won't accept our commands"],503)->send();
        }

    
        $response = false;
        $break = false;
        while(!$break && $line = fgets($this->_socket)) {
            if (!empty($terminationString) && strstr($line, $terminationString) !== FALSE ) {
                //found termination string
                $break = true;
                if (!$stripTerminator) {
                    $response .= $line;
                }
                //what about extra chars after?
            } else {
                $response .= $line;
                
            }

        }
        //$response = stream_get_contents($this->_socket);

        if ($response == false) {
            Response::make(['message' => "Asterisk manager did not respond"],503)->send();
        }
        return $response;
    }

    /**
     * If not already connected then connect to the Asterisk server
     * otherwise close active connection and reconnect
     *
     * @return bool
     */
    public function connect()
    {
        if ($this->_socket) {
            $this->close();
        }
        
        if ($this->_socket = fsockopen($this->server, $this->port)) {
            stream_set_timeout($this->_socket, 3);
            return true;
        }
        
        Response::make(['message' => "AMI connect failed"],503)->send();
    }

    /**
     * Login into Asterisk Manager interface given the user credentials
     *
     * @param string $username The username to access the interface
     * @param string $password The password defined in manager interface of server
     * @param string $authtype Enabling the ability to handle encrypted connections
     * 
     * @return bool
     */
    public function login($username, $password, $authtype = null, $eventsoff = true)
    {
        $this->_checkSocket();
        $events = $eventsoff ? "Events: off\r\n": "";
        
        if (strtolower($authtype) == 'md5') {
            $response = $this->_sendCommand("Action: Challenge\r\n"
                ."AuthType: MD5\r\n\r\n");
            if (strpos($response, "Response: Success") !== false) {    
                $challenge = trim(substr($response, 
                    strpos($response, "Challenge: ")));

                $md5_key  = md5($challenge . $password);
                $response = $this->_sendCommand("Action: Login\r\nAuthType: MD5\r\n"
                    ."Username: {$username}\r\n"
                    ."Key: {$md5_key}\r\n$events\r\n");
            } else {
//                throw new Net_AsteriskManagerException(
//                    Net_AsteriskManagerException::AUTHFAIL
//                );
                return resoponse()->json(['Error' => 'AMI auth failed']);
            }
        } else {
            $response = $this->_sendCommand("Action: login\r\n"
                ."Username: {$username}\r\n"
                ."Secret: {$password}\r\n$events\r\n", 
                'Message: Authentication', false);
            // Terminator stops at the Message line and leaves the packet's
            // trailing blank line on the socket. The next UntilBlankLine read
            // would otherwise treat that leftover as an empty CoreStatus reply.
            $this->_drainUntilBlankLine();
        }

        if (strpos($response, "Message: Authentication accepted") != false) {
            return true;
        }

        Response::make(['message' => "AMI auth failed"],503)->send();
    }

    /**
     * Logout of the current manager session attached to $this::socket
     * 
     * @return bool
     */
    public function logout()
    {
        $this->_checkSocket();
        
        $this->_sendCommand("Action: Logoff\r\n\r\n");

        return true;
    }

    /**
     * Close the connection
     *
     * @return bool
     */
    public function close()
    {
        $this->_checkSocket();

        return fclose($this->_socket);
    }

    /**
     * Send a command to the Asterisk CLI interface. Acceptable commands 
     * are dependent on the Asterisk installation.
     *
     * @param string $command Command to execute on server
     *
     * @return string|bool
     */
    public function command($command)
    {
        $this->_checkSocket();
    
        $response = $this->_sendCommand("Action: Command\r\n"
            ."Command: $command\r\n\r\n", "--END COMMAND--");

        if (strpos($response, 'No such command') !== false) {

            Response::make(['message' => "No AMI Command in input"],503)->send();
        }
        return $response;
    }

    /**
     * Send a query to the AMI. Acceptable commands 
     * are dependent on the Asterisk installation.
     *
     * @param string $command Command to execute on server
     *
     * @return string|bool
     */
    public function amiQuery($query)
    {
        $this->_checkSocket();
        $query .= "\r\n";
        Log::info("Ami Running query\n $query");
        $response = $this->_sendCommand($query);

//        if (strpos($response, 'No such command') !== false) {
//
//            Response::make(['message' => "No AMI Command in input"],503)->send();
//        }
        Log::info("Ami Response\n $response \n\n");
        return $response;
    }

    /**
     * Send an AMI command and read until a blank line (AMI response end).
     * Avoids waiting for socket timeout when no terminator is used.
     *
     * @param string $query AMI command (e.g. "Action: PJSIPShowEndpoint\r\nEndpoint: 101")
     * @return string Raw response up to and including the blank line
     */
    public function amiQueryUntilBlankLine($query)
    {
        $this->_checkSocket();
        if (substr($query, -4) !== "\r\n\r\n") {
            $query .= "\r\n\r\n";
        }
        if (!fwrite($this->_socket, $query)) {
            Response::make(['message' => "Asterisk won't accept our commands"], 503)->send();
        }
        $response = '';
        $started = false;
        while (($line = fgets($this->_socket)) !== false) {
            // Drop leftover blank lines from a previous packet so this read
            // does not terminate before the AMI response arrives.
            if (! $started && trim($line) === '') {
                continue;
            }
            $started = true;
            $response .= $line;
            if (trim($line) === '') {
                break;
            }
        }
        if ($response === false || $response === '') {
            Response::make(['message' => "Asterisk manager did not respond"], 503)->send();
        }
        return $response;
    }

    /**
     * Consume remaining lines of the current AMI packet through its blank line.
     */
    private function _drainUntilBlankLine(): void
    {
        while (($line = fgets($this->_socket)) !== false) {
            if (trim($line) === '') {
                break;
            }
        }
    }

    /**
     * PJSIPShowEndpoint for live IP/latency parsing — legacy-PBX-compatible read pattern.
     *
     * Accumulates lines until the first line containing "ListItems" (same termination as legacy
     * AsteriskManager::_sendCommand(..., 'ListItems')), then drains the rest of this action until
     * EventList: Complete / EndpointDetailComplete without appending, so the AMI socket is ready
     * for the next command and we avoid holding a huge response string.
     *
     * If "ListItems" never appears, falls back to reading until Complete (same end state as
     * amiQueryUntilComplete).
     *
     * @param string $query e.g. "Action: PJSIPShowEndpoint\r\nEndpoint: {id}"
     * @return string Prefix of the AMI response (through first ListItems line, or full if no ListItems)
     */
    public function amiPjsipShowEndpointForLive($query)
    {
        $this->_checkSocket();
        if (substr($query, -4) !== "\r\n\r\n") {
            $query .= "\r\n\r\n";
        }
        if (!fwrite($this->_socket, $query)) {
            Response::make(['message' => "Asterisk won't accept our commands"], 503)->send();
        }
        $response = '';
        $sawListItems = false;
        $maxOuter = 5000;
        $outer = 0;
        while (($line = fgets($this->_socket)) !== false && ++$outer <= $maxOuter) {
            $response .= $line;
            if (strstr($line, 'ListItems') !== false) {
                $sawListItems = true;
                $maxDrain = 800;
                $drain = 0;
                while (++$drain <= $maxDrain) {
                    $line2 = fgets($this->_socket);
                    if ($line2 === false) {
                        break;
                    }
                    if (preg_match('/^EventList:\s*Complete/i', trim($line2)) ||
                        preg_match('/^Event:\s*EndpointDetailComplete/i', trim($line2))) {
                        fgets($this->_socket);
                        break;
                    }
                }
                break;
            }
            if (preg_match('/^EventList:\s*Complete/i', trim($line)) ||
                preg_match('/^Event:\s*EndpointDetailComplete/i', trim($line))) {
                $nextLine = fgets($this->_socket);
                if ($nextLine !== false) {
                    $response .= $nextLine;
                }
                break;
            }
        }
        if ($response === '') {
            Response::make(['message' => "Asterisk manager did not respond"], 503)->send();
        }
        return $response;
    }

    /**
     * Send an AMI command and read until EventList: Complete (for multi-event responses like PJSIPShowEndpoint).
     * Reads all events including ContactDetail which contains IP and latency info.
     *
     * @param string $query AMI command (e.g. "Action: PJSIPShowEndpoint\r\nEndpoint: pxfq5JbM")
     * @return string Raw response including all events until completion
     */
    public function amiQueryUntilComplete($query)
    {
        $this->_checkSocket();
        if (substr($query, -4) !== "\r\n\r\n") {
            $query .= "\r\n\r\n";
        }
        if (!fwrite($this->_socket, $query)) {
            Response::make(['message' => "Asterisk won't accept our commands"], 503)->send();
        }
        $response = '';
        $foundComplete = false;
        while (($line = fgets($this->_socket)) !== false) {
            $response .= $line;
            // Check for completion markers
            if (preg_match('/^EventList:\s*Complete/i', trim($line)) || 
                preg_match('/^Event:\s*EndpointDetailComplete/i', trim($line))) {
                $foundComplete = true;
                // Read one more blank line if present
                $nextLine = fgets($this->_socket);
                if ($nextLine !== false) {
                    $response .= $nextLine;
                    if (trim($nextLine) === '') {
                        break;
                    }
                }
                break;
            }
        }
        if ($response === false || $response === '') {
            Response::make(['message' => "Asterisk manager did not respond"], 503)->send();
        }
        return $response;
    }

    /**
     * A simple 'ping' command which the server responds with 'pong'
     *
     * @return bool
     */
    public function ping()
    {
        $this->_checkSocket();

        $response = $this->_sendCommand("Action: Ping\r\n\r\n", "Response", false);
        if (strpos($response, "Pong") === false) {
            return false;
        }
        return true;
    }

    /**
     * Make a call to an extension with a given channel acting as the originator
     *
     * @param string  $extension The number to dial
     * @param string  $channel   The channel where you wish to originate the call
     * @param string  $context   The context that the call will be dropped into 
     * @param string  $cid       The caller ID to use
     * @param integer $priority  The priority of this command
     * @param integer $timeout   Timeout in milliseconds before attempt dropped
     * @param array   $variables An array of variables to pass to Asterisk
     * @param string  $action_id A unique identifier for this command
     *
     * @return bool
     */
    public function originateCall($extension, 
                           $channel, 
                           $context, 
                           $cid, 
                           $priority = 1, 
                           $timeout = 30000, 
                           $variables = null, 
                           $action_id = null)
    {
        $this->_checkSocket();
        
        $command = "Action: Originate\r\nChannel: $channel\r\n"
            ."Context: $context\r\nExten: $extension\r\nPriority: $priority\r\n"
            ."Callerid: $cid\r\nTimeout: $timeout\r\n";
        if (!empty($variables)) {
            if (count($variables) > 0) {
                $chunked_vars = array();
                foreach ($variables as $key => $val) {
                    $chunked_vars[] = "$key=$val";
                }
                $chunked_vars = implode('|', $chunked_vars);
                $command     .= "Variable: $chunked_vars\r\n";
            }
        }

        if ($action_id) {
            $command .= "ActionID: $action_id\r\n";
        }
//        syslog(LOG_WARNING, "command=" . $command);
        $this->_sendCommand($command."\r\n");
        return true;
    }

    /**
     * Returns a list of queues and their status
     *
     * @return string|bool
     */
    public function getQueues()
    {
        $this->_checkSocket();

        $response = $this->_sendCommand("Action: Queues\r\n\r\n");
        return $response;
    }
    
    /**
     * Returns a list of queues and their status
     *
     * @return string|bool
     */
    public function getQueueStatus($queue,$member)
    {
        $this->_checkSocket();
        
        $command = "Action: QueueStatus\r\n"
					. "Queue: $queue\r\n"
                    . "Member: $member\r\n";

        $response = $this->_sendCommand("Action: QueueStatus\r\nQueue: $queue\r\nMember: $member\r\nr\n");
        echo $response;
        return $response;
    }    

    /**
     * Add a handset to a queue on the server
     * 
     * @param string  $queue   The name of the queue you wish to add the handset too
     * @param string  $handset The handset to add, e.g. SIP/234
     * @param integer $penalty Penalty
     * 
     * @return bool
     */
    public function queueAdd($queue, $handset, $penalty = null)
    {
        $this->_checkSocket();
        
        $command = "Action: QueueAdd\r\nQueue: $queue\r\n"
                    ."Interface: $handset\r\n";

        if ($penalty) {
            $this->_sendCommand($command."Penalty: $penalty\r\n\r\n");
            return true;
        }

        $this->_sendCommand($command."\r\n");
        return true;
    }

    /**
     * Remove a handset from the given queue
     * 
     * @param string $queue   The queue you wish to perform this action on
     * @param string $handset The handset you wish to remove (e.g. SIP/200)
     *
     * @return bool
     */
    public function queueRemove($queue, $handset) 
    {
        $this->_checkSocket();
        
        $this->_sendCommand("Action: QueueRemove\r\nQueue: $queue\r\n"
            ."Interface: $handset\r\n\r\n");

        return true;
    }

    /**
     * Monitor(record) a channel to given file in given format
     *
     * @param string  $channel  Channel to monitor (e.g. SIP/234, ZAP/1)
     * @param string  $filename The filename to save to
     * @param string  $format   The format of the file (e.g. gsm, wav)
     * @param integer $mix      Boolean 1 or 0 on whether to mix
     *
     * @return bool
     */
    public function startMonitor($channel, $filename, $format, $mix = null)
    {
        
        $this->_checkSocket();
        
        $response = $this->_sendCommand("Action: Monitor\r\nChannel: $channel\r\n"
                               ."File: $filename\r\nFormat: $format\r\n"
                               ."Mix: $mix\r\n\r\n");
        
        if (strpos($response, "Success") === false) {

            Response::make(['message' => "AMI Monitor request failed"],503)->send();

        } else {
            return true;
        }
    }

    /**
     * Stop monitoring a channel
     * 
     * @param string $channel The channel you wish to stop monitoring
     *
     * @return bool
     */
    public function stopMonitor($channel)
    {
        $this->_checkSocket();
        
        $this->_sendCommand("Action: StopMonitor\r\n"
                            ."Channel: $channel\r\n\r\n");
        return true;
    }

    /**
     * Get the status information for a channel
     *
     * @param string $channel The channel to query
     * 
     * @return string|string
     */
    public function getChannelStatus($channel = null)
    {
        $this->_checkSocket();
        
        $response = $this->_sendCommand("Action: Status\r\nChannel: "
            ."$channel\r\n\r\n");
        
        return $response;
    }

    /**
     * Get live channel info
     *
     * @param string $channel (null)
     * 
     * @return string|string
     */
    public function getCoreShowChannels()
    {
        $this->_checkSocket();
        
        $response = $this->_sendCommand("Action: CoreShowChannels\r\n\r\n");        
        return $response;
    }    

    /**
     * Get a list of SIP peers and their status
     *
     * @return string|bool
     */
    public function getSipPeers()
    {
        $this->_checkSocket();

        $response = $this->_sendCommand("Action: Sippeers\r\n\r\n", 'ListItems', false);
        return $response;
    }

    /**
     * Returns a list of items for a specific SIP peer.
     *
     * @return string
     */
    public function getSipPeer($peer)
    {
        $this->_checkSocket();

        $response = $this->_sendCommand("Action: SIPshowpeer\r\n"
            . "Parameters: ActionID\r\n\r\n" . "Peer: $peer\r\n\r\n");
        return $response;
    }    

    /**
     * Return a list of IAX peers and their status
     *
     * @return string|bool
     */
    public function getIaxPeers() 
    {
        $this->_checkSocket();

        $response = $this->_sendCommand("Action: IAXPeers\r\n\r\n", 'ListItems', false);
        return $response;      
    }

    /**
     * Returns a list of all parked calls on the server.
     *
     * @return string
     */
    public function parkedCalls()
    {
        $this->_checkSocket();

        $response = $this->_sendCommand("Action: ParkedCalls\r\n"
            ."Parameters: ActionID\r\n\r\n", 'ParkedCallsComplete');
        return $response;
    }
    
    /**
     * Database functions — native AMI DBGet/DBPut/DBDel (not CLI "database …" Command).
     * Much faster than Action: Command for runtime panel saves.
     */
    private function _sanitizeAstdbSegment(string $segment): string
    {
        return str_replace(["\r", "\n"], '', $segment);
    }

    /** Read one AMI action response packet (lines until blank line). */
    private function _readActionResponse(): string
    {
        $response = '';
        while ($line = fgets($this->_socket)) {
            $response .= $line;
            if (rtrim($line, "\r\n") === '') {
                break;
            }
        }
        return $response;
    }

    /** Read DBGet response (Success ack + DBGetResponse event + DBGetComplete). */
    private function _readDbGetResponse(): string
    {
        $response = '';
        while ($line = fgets($this->_socket)) {
            $response .= $line;
            if (strpos($line, 'DBGetComplete') !== false) {
                break;
            }
            if (strpos($response, 'Response: Error') !== false && rtrim($line, "\r\n") === '') {
                break;
            }
        }
        return $response;
    }

	public function GetDB($family, $key) {
        $this->_checkSocket();
        $family = $this->_sanitizeAstdbSegment($family);
        $key = $this->_sanitizeAstdbSegment($key);

        if (!fwrite($this->_socket, "Action: DBGet\r\nFamily: {$family}\r\nKey: {$key}\r\n\r\n")) {
            Response::make(['message' => "Asterisk won't accept our commands"], 503)->send();
        }

        $response = $this->_readDbGetResponse();
        if (strpos($response, 'Response: Error') !== false) {
            return '';
        }
        // Native AMI DBGet uses Val: on DBGetResponse (not CLI "Value:").
        if (preg_match('/^Val: (.+)$/m', $response, $matches)) {
            return trim($matches[1]);
        }
        return '';
	}

	public function PutDB($family, $key, $value) {
        $this->_checkSocket();
        $family = $this->_sanitizeAstdbSegment($family);
        $key = $this->_sanitizeAstdbSegment($key);
        $value = $this->_sanitizeAstdbSegment((string) $value);

        if (!fwrite($this->_socket, "Action: DBPut\r\nFamily: {$family}\r\nKey: {$key}\r\nVal: {$value}\r\n\r\n")) {
            Response::make(['message' => "Asterisk won't accept our commands"], 503)->send();
        }

        $response = $this->_readActionResponse();
        return strpos($response, 'Response: Success') !== false;
	}

    public function DelDB($family, $key) {
        $this->_checkSocket();
        $family = $this->_sanitizeAstdbSegment($family);
        $key = $this->_sanitizeAstdbSegment($key);

        if (!fwrite($this->_socket, "Action: DBDel\r\nFamily: {$family}\r\nKey: {$key}\r\n\r\n")) {
            Response::make(['message' => "Asterisk won't accept our commands"], 503)->send();
        }

        $response = $this->_readActionResponse();
        // Missing key is fine when clearing legacy pkey entries.
        return strpos($response, 'Response: Success') !== false
            || strpos($response, 'Database entry not found') !== false;
    }

    /**
     * Hangup a live channel 
     *
     * @param string $channel 
     * 
     * @return string|string
     */
public function Hangup($technology,$channel) {

    $this->_checkSocket();
        
    $response = $this->_sendCommand("Action: Hangup\r\nChannel: "
        . $technology . "/" . $channel . "\r\n\r\n");
    
    return $response;
}



/*	Haven't done this yet - PBX doesn't need it
 * 
	public function GetFamilyDB($family) {
	$wrets = $this->Query("Action: Command\r\nCommand: database show $family\r\n\r\n");
	if ($wrets) {
		$value_start = strpos($wrets, "Response: Follows\r\n") + 19;
		$value_stop = strpos($wrets, "--END COMMAND--\r\n", $value_start);
		if ($value_start > 18) {
			$wrets = substr($wrets, $value_start, $value_stop - $value_start);
		}
		$lines = explode("\n", $wrets);
		foreach($lines as $line) {
			if (strlen($line) > 4) {
				$value_start = strpos($line, ": ") + 2;
				$value_stop = strpos($line, " ", $value_start);
				$key = trim(substr($line, strlen($family) + 2, strpos($line, " ") - strlen($family) + 2));
				$value = trim(substr($line, $value_start));
			}
		}
		return $value;
	}
	return FALSE;
}
*/ 
}

?>

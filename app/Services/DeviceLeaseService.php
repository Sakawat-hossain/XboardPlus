<?php
namespace App\Services;

use App\Models\{Server, User};
use Illuminate\Support\Facades\Redis;

/** Authoritative, atomic concurrent-source-IP leases. Telemetry hashes are not admission state. */
class DeviceLeaseService
{
    public const TTL = 30;
    private const SCRIPT = <<<'LUA'
local op, member, ip, lim = ARGV[1], ARGV[2], ARGV[3], tonumber(ARGV[4])
local clock = redis.call('TIME')
local now = tonumber(clock[1]) * 1000 + math.floor(tonumber(clock[2]) / 1000)
local ttl = tonumber(ARGV[5])
local expired = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', now)
for _, value in ipairs(expired) do redis.call('HDEL', KEYS[2], value) end
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now)
if op == 'release' then
 redis.call('ZREM', KEYS[1], member); redis.call('HDEL', KEYS[2], member); return 1
end
local exists = redis.call('ZSCORE', KEYS[1], member)
if op == 'renew' and not exists then return 0 end
local all = redis.call('ZRANGE', KEYS[1], 0, -1)
local ips, count = {}, 0
for _, value in ipairs(all) do
 local address = string.match(value, '^([^|]+)|')
 local order = tonumber(redis.call('HGET', KEYS[2], value) or '0')
 if not ips[address] then ips[address] = order; count = count + 1
 elseif order < ips[address] then ips[address] = order end
end
if lim > 0 then
 if not exists and not ips[ip] and count >= lim then return 0 end
 if count > lim then
  local ranked = {}; for address, order in pairs(ips) do table.insert(ranked, {address,order}) end
  table.sort(ranked,function(a,b) return a[2] < b[2] end)
  local allowed = false
  for i=1,math.min(lim,#ranked) do if ranked[i][1] == ip then allowed=true end end
  if not allowed then redis.call('ZREM',KEYS[1],member);redis.call('HDEL',KEYS[2],member);return 0 end
 end
end
if not exists then local seq=redis.call('INCR',KEYS[3]);redis.call('HSET',KEYS[2],member,seq) end
redis.call('ZADD',KEYS[1],now+ttl*1000,member)
for _, key in ipairs(KEYS) do redis.call('EXPIRE',key,ttl*2) end
return 1
LUA;

    public function apply(Server $node, string $operation, int $userId, string $ip, string $leaseId, ?User $user = null): bool
    {
        // Canonicalize mapped IPv4/IPv6 so alternate spellings cannot consume/bypass slots.
        $packed = @inet_pton($ip);
        if ($packed === false) return false;
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0",10)."\xff\xff") $packed=substr($packed,12);
        $ip=inet_ntop($packed);
        if (!in_array($operation,['claim','renew','release'],true) || !preg_match('/\A[a-f0-9]{32}\z/',$leaseId)) return false;
        $limit=0;
        if ($operation !== 'release') {
            $user ??= User::find($userId);
            $groups=array_map('strval',$node->group_ids ?? []);
            if (!$node->enabled || !$user || !$user->isAvailable() || !in_array((string)$user->group_id,$groups,true)) return false;
            $limit=max(0,(int)$user->device_limit);

            // Fail closed for limited accounts when client source IP cannot be reliably identified.
            if ($limit > 0) {
                if ($ip === '0.0.0.0' || $ip === '::') {
                    return false;
                }
                if ((bool) data_get($node->protocol_settings, 'opaque_relay', false)
                    || data_get($node->protocol_settings, 'device_identity') === 'opaque_relay') {
                    return false;
                }
                $legacyRelayIps = DeviceSync::getLegacyRelayIps();
                if (!empty($legacyRelayIps) && in_array($ip, $legacyRelayIps, true)) {
                    return false;
                }
            }

            if (DeviceSync::isHiddenRelayParent($node)) {
                // Hidden backend behind an enforcing proxy edge validates availability/group without claiming a duplicate lease slot.
                return true;
            }
        }
        // Braces keep all keys in one Redis Cluster hash slot for this user.
        $base='device_lease:{'.$userId.'}';
        $member=$ip.'|'.$node->id.'|'.$leaseId;
        return (bool) Redis::eval(self::SCRIPT,3,$base.':active',$base.':order',$base.':sequence',$operation,$member,$ip,$limit,self::TTL);
    }
}

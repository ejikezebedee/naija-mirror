#!/bin/bash
# Called over the owner's existing kvm4 admin connection from the reviewed checkout.
set -euo pipefail
umask 077
[[ $(id -u) == 0 && $(hostname -s) == srv1159488 ]] || exit 64
[[ $(awk '/MemAvailable:/{print $2}' /proc/meminfo) -gt 2500000 ]] || { echo 'Insufficient RAM headroom'; exit 1; }
stage=app-drtqdwmqqdam7nuregtbkpny
prod=app-hrqivekvguedt1qcbt9ykqey
name=mirror-language-v1
if docker container inspect "$name" >/dev/null 2>&1; then
    echo 'Service already installed. Check its current health before replacing.'
    exit 73
fi
root=$(mktemp -d)
cd "$root"
trap 'rm -f -- Dockerfile engine.py weights.py; rmdir "$root"' EXIT
tar -xf - Dockerfile engine.py weights.py
chmod 0644 engine.py weights.py Dockerfile
docker build --quiet -t "$name" .
docker run --rm --network none --cpus=1.5 --memory=1600m "$name" python engine.py --test
userid=$(docker exec "$prod" id -u www-data)
groupid=$(docker exec "$prod" id -g www-data)
[[ $userid != 0 && $(docker exec "$stage" id -u www-data) == "$userid" ]]
mounts=()
for scope in stage prod; do
    app=${!scope}
    folder=$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/var/www/html/storage/app"}}{{.Source}}{{end}}{{end}}' "$app")
    [[ -d "$folder" && "$folder" == /* && ! -L "$folder/mirror-language" ]]
    install -d -o "$userid" -g "$groupid" -m 0750 "$folder/mirror-language"
    mounts+=(--mount "type=bind,src=$folder/mirror-language,dst=/$scope")
    if ! docker exec "$app" test -s storage/app/geoip/dbip-country-lite.mmdb; then
        docker exec "$app" php artisan analytics:geoip-update
    fi
done
docker run -d --name "$name" --restart unless-stopped --network none --read-only \
    --security-opt no-new-privileges --cap-drop ALL --pids-limit 64 --memory=1600m --cpus=1.5 \
    --user "$userid:$groupid" --tmpfs /tmp:rw,noexec,nosuid,size=32m "${mounts[@]}" "$name"
for app in "$stage" "$prod"; do
    docker exec -u www-data "$app" php -r '
        require "vendor/autoload.php";
        $geo=new MaxMind\Db\Reader("storage/app/geoip/dbip-country-lite.mmdb");
        if (!isset($geo->get("8.8.8.8")["country"]["iso_code"])) exit(3);
        for($i=0;$i<30;$i++){
            $sock=@stream_socket_client("unix://".getcwd()."/storage/app/mirror-language/engine.sock");
            if($sock){
                stream_set_timeout($sock,2);
                fwrite($sock,json_encode(["lang"=>"de","texts"=>["The government has announced new funding for schools in Nigeria."]])."\n");
                $answer=json_decode((string) fgets($sock),true);
                fclose($sock);
                if(str_contains($answer[0]??"","Regierung")){echo "GeoIP and German translation OK\n"; exit(0);}
            }
            sleep(1);
        }
        exit(1);
    '
done
echo 'The Naija Mirror translation service is ready.'

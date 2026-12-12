#!/bin/bash
# usage: run.sh ARM(native|map) CASE(C1..C4) REP
set -u
arm=$1; case_id=$2; rep=$3
here="${V207_DIR:?set V207_DIR to the experiment directory}"
target=$(python3 -c "import json;print([c['target'] for c in json.load(open('$here/frozen-cases.json'))['cases'] if c['id']=='$case_id'][0])")
extra=""
[ "$case_id" = C1 ] && extra=" This is an interface method: also include calls that reach any implementation of it."
prompt="You are preparing a signature change of the PHP method \`$target\` in this repository.$extra List every call site in src/ and tests/ that invokes this method and would therefore have to be reviewed. Do not modify any file. End your answer with ONLY a JSON object of the form {\"sites\":[{\"file\":\"src/Example.php\",\"line\":123}]}, paths relative to the repository root, one entry per call site, line = the line of the method call."
if [ "$arm" = map ]; then
  dir=$here/base
  prompt="$prompt A prebuilt, current, PHPStan-backed code map of this checkout is available: \`vendor/bin/agent-map callers '<Fully\\Qualified\\Class::method>' --format=json\` lists resolved call sites (\`vendor/bin/agent-map --help\` for more). You may use it."
  tools="Read,Grep,Glob,Bash"; allowed="Bash(vendor/bin/agent-map:*)"
else
  dir=$here/native; tools="Read,Grep,Glob"; allowed=""
fi
out=$here/runs/$arm-$case_id-r$rep; mkdir -p $out
iso=$(mktemp -d $here/iso.XXXXXX)
printf '%s' "$prompt" > $out/prompt.txt
cd $dir
start=$(date +%s.%N)
env -u CLAUDE_ADDITIONAL_DIRECTORIES -u CLAUDE_CODE_ADDITIONAL_DIRECTORIES_CLAUDE_MD HOME=$iso CLAUDE_CONFIG_DIR=$iso/.claude CLAUDE_CODE_DISABLE_AUTO_MEMORY=1 \
 timeout 900 claude -p "$prompt" --model "${MODEL:?set MODEL to the session model}" --output-format stream-json --verbose --max-turns 40 \
 --strict-mcp-config --disable-slash-commands --no-session-persistence --setting-sources "" \
 --tools "$tools" ${allowed:+--allowedTools "$allowed"} < /dev/null > $out/stream.jsonl 2> $out/stderr.log
rc=$?
end=$(date +%s.%N)
python3 -c "import json;print(json.dumps({'arm':'$arm','case':'$case_id','rep':$rep,'exit':$rc,'wall_s':round($end-$start,2),'iso':'$iso'}))" > $out/run.json
rm -rf $iso
cat $out/run.json

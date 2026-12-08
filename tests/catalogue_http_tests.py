#!/usr/bin/env python3
"""Real loopback PHP route regression using disposable synthetic-only root.
Never contacts providers; never places test approvals or cache in tracked/release storage.
"""
from pathlib import Path
from datetime import datetime, timezone, timedelta
import tempfile, shutil, subprocess, json, urllib.request, urllib.error, urllib.parse, time, socket, os, re
ROOT=Path(__file__).resolve().parents[1]
count=0
def check(name, condition):
    global count
    assert condition, name
    count+=1;print('PASS '+name,flush=True)
with tempfile.TemporaryDirectory(prefix='oj-catalogue-http-') as td:
    r=Path(td)
    for d in ['src','public','config','content','SOURCE_OF_TRUTH_REFERENCE']:
        shutil.copytree(ROOT/d,r/d)
    for name in ['RELEASE_MANIFEST.json','module_status.json']:
        shutil.copy2(ROOT/name,r/name)
    (r/'storage').mkdir(mode=0o700); (r/'storage/provider_rights').mkdir(mode=0o700)
    now=datetime.now(timezone.utc); day=now.strftime('%Y-%m-%d'); stamp=(now-timedelta(minutes=10)).strftime('%Y-%m-%dT%H:%M:%SZ')
    policy={'enabled':True,'checked_at':day,'terms_url':'https://jobicy.com/jobs-rss-feed','canonical_source_required':True,'allow_resyndication':False,'allow_jobposting_schema':False}
    (r/'config/provider_policy.json').write_text(json.dumps({'jobicy':policy}))
    approval=r/'storage/provider_rights/jobicy.json';approval.write_text(json.dumps({'schema_version':1,'provider':'jobicy','reviewed_at':day,'terms_url':policy['terms_url'],'reviewer_role':'owner','scope':'source_linked_listing_only','approved_for_single_source_display':True,'review_notes':'SYNTHETIC test assertion, never real owner approval or legal evidence.'}));approval.chmod(0o600)
    rows=[]
    for i in range(1,56):
        url=f'https://jobicy.com/jobs/test-{i}'
        rows.append(dict(id=f'provider:jobicy:{i}',origin='provider',provider='jobicy',provider_job_id=str(i),source_policy_id='provider_jobicy_source_link_only',title=f'Synthetic role {i:02}',company_name='Test company',source_url=url,apply_url=url,work_mode='remote',work_country='US',description='Synthetic test only',first_seen_at=stamp,last_seen_at=stamp,last_verified_at=stamp,source_published_at=None,source_updated_at=None,valid_through=None,availability='active',display_status='visible',eligible_from_in='unknown',location_eligibility='unknown',time_zone_eligibility='unknown',eligibility_evidence=[],rights=dict(attribution_required=True,allow_jobposting_schema=False,allow_resyndication=False),salary_min='1234.50',salary_max='1234.50',salary_currency='USD',salary_period='year'))
    rows[1]['salary_max']='2000.00'; rows[2]['display_status']='held'; rows[3]['work_country']=None
    (r/'storage/jobs.json').write_text(json.dumps({'jobs':rows,'providers':{'jobicy':{'from_fixture':False}}}))
    with socket.socket() as s: s.bind(('127.0.0.1',0));port=s.getsockname()[1]
    env=dict(os.environ,RELEASE_READY='0',SOURCE_LIVE_SYNC_ENABLED='1',SOURCE_JOBICY_RIGHTS_REVIEWED='1',SOURCE_HIMALAYAS_RIGHTS_REVIEWED='0',EMPLOYER_PUBLIC_ENABLED='0',ANALYTICS_ENABLED='0')
    with (r/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(r/'public'),str(r/'public/router.php')],env=env,stdout=log,stderr=log,cwd=r)
        def get(path):
            try:
                with urllib.request.urlopen(f'http://127.0.0.1:{port}'+path,timeout=5) as res:return res.status,res.read().decode()
            except urllib.error.HTTPError as e:return e.code,e.read().decode()
        try:
            for _ in range(30):
                try:get('/jobs');break
                except OSError:time.sleep(.1)
            a=get('/jobs?country=US&salary=disclosed');check('Real paginated search returns bounded 24 records',a[0]==200 and a[1].count('class="job-card"')==24 and '53 visible results' in a[1] and 'Page 1 of 3' in a[1])
            b=get('/jobs?country=US&salary=disclosed&page=2');check('Next result page shows different cards and keeps filters',b[0]==200 and b[1].count('class="job-card"')==24 and 'Page 2 of 3' in b[1] and 'country=US' in b[1] and set(re.findall(r'data-job-id="([^"]+)"',a[1])).isdisjoint(re.findall(r'data-job-id="([^"]+)"',b[1])))
            check('Invalid country yields no records', '0 visible results' in get('/jobs?country=ZZ')[1]);check('Held job detail returns 404',get('/jobs/jobicy/3/view')[0]==404)
            detail=get('/jobs/jobicy/1/view');check('Decision Card retains exact Apply link and tool transfer',detail[0]==200 and 'https://jobicy.com/jobs/test-1' in detail[1] and '/tools/salary-savings?listing=provider%3Ajobicy%3A1' in detail[1] and 'Last verification' in detail[1])
            u=urllib.parse.quote('provider:jobicy:1',safe='');tool=get('/tools/salary-savings?listing='+u);check('Salary prefill requires gross/net decision',tool[0]==200 and 'value="1234.50"' in tool[1] and 'Choose gross or net' in tool[1] and 'value="annual" selected' in tool[1] and 'value="USD"' in tool[1]);
            compare=get('/tools/offer-compare?listing='+u);check('Offer prefill requires explicit assumption',compare[0]==200 and 'value="1234.50"' in compare[1] and 'I have reviewed the amount' in compare[1])
            check('Range does not produce exact prefill','No currently verified exact salary' in get('/tools/salary-savings?listing=provider%3Ajobicy%3A2')[1]);check('Held record cannot prefill','No currently verified exact salary' in get('/tools/salary-savings?listing=provider%3Ajobicy%3A3')[1]);
            (r/'storage/quarantine.json').write_text(json.dumps({'provider:jobicy:1':{'held':True}}));check('Quarantine immediately suppresses detail and prefill',get('/jobs/jobicy/1/view')[0]==404 and 'No currently verified exact salary' in get('/tools/salary-savings?listing='+u)[1]);
            approval.unlink();check('Revoked rights suppress browse, detail and radar','0 visible results' in get('/jobs')[1] and get('/jobs/jobicy/2/view')[0]==404 and 'Synthetic role' not in get('/my-career')[1]);
            check('Preview remains noindex and launch sitemap withheld','noindex,nofollow' in a[1] and get('/sitemap.xml')[0]==404)
        finally:
            server.terminate();server.wait(timeout=5)
        # With synthetic source permission and existing healthy legacy cache, an explicit
        # SQL configuration failure must never fall back to that cache.
        approval.write_text(json.dumps({'schema_version':1,'provider':'jobicy','reviewed_at':day,'terms_url':policy['terms_url'],'reviewer_role':'owner','scope':'source_linked_listing_only','approved_for_single_source_display':True,'review_notes':'SYNTHETIC test assertion, never real owner approval or legal evidence.'}));approval.chmod(0o600)
        env.update(OJ_JOB_STORE='master',OJ_MASTER_DB='invalid')
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(r/'public'),str(r/'public/router.php')],env=env,stdout=log,stderr=log,cwd=r)
        try:
            for _ in range(30):
                try:get('/jobs');break
                except OSError:time.sleep(.1)
            a=get('/jobs');check('Explicit SQL failure hides healthy JSON cache and explains outage',a[0]==200 and '0 visible results' in a[1] and 'Job catalogue temporarily unavailable' in a[1] and 'Synthetic role' not in a[1])
            check('SQL failure cannot reveal legacy job detail',get('/jobs/jobicy/2/view')[0]==404)
            check('Career tools remain accessible on SQL failure',get('/tools/salary-savings')[0]==200)
        finally:
            server.terminate();server.wait(timeout=5)
print(f'{count} real local HTTP checks passed; all data synthetic and destroyed.')

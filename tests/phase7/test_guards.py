"""Negative controls. No PHP process, network destination or trial directory required."""
import json
import runpy
import tempfile
import unittest
from unittest.mock import patch
from collections import Counter
from pathlib import Path

TESTS=Path(__file__).resolve().parents[1]
T=runpy.run_path(str(TESTS/'autonomous-trial-v7.py'))
from phase7.score import Book, scoped_read
from phase7.watch import classify, make_pulse


class Controls(unittest.TestCase):
    def setUp(self):
        self.roles=json.loads((TESTS/'fixtures/autonomous-cases-v7.json').read_bytes())
        self.book=Book(self.roles,T['BOUNDS'],T['LIMITS'])
        self.faults=Counter()
        self.read=dict(owner=1,role='commerce',receipt=137,status='ready',count=4,
                       checked=10,attempt=10,due=0,source='a'*64)
        self.turn=dict(primary=[self.read],cpu_seconds=2,peak_bytes=4096,db_bytes=4096,
                       db_probe_ms=0.2,worker_ms=100,fixture_calls=2,prompt_bytes=800,answer_bytes=80)

    def cards(self,t):
        return self.book.finish(t,False,{r:0 for r in self.roles},[],self.faults,set())

    def test_remediation_cannot_start_a_day(self):
        self.check_day_blocked('vp3-specialist-remediation')

    def test_room_candidate_cannot_start_a_day(self):
        self.check_day_blocked('phase7/combined-room-motion-1345')

    def check_day_blocked(self, branch):
        self.assertIn(branch, T['REHEARSAL_BRANCHES'])
        with tempfile.TemporaryDirectory() as parent:
            out = Path(parent) / 'unused'
            with patch('subprocess.check_output', return_value=branch + '\n'), \
                 patch.dict(T['run'].__globals__, run_isolated=self.fail), \
                 patch('os.umask'):
                with self.assertRaisesRegex(RuntimeError, 'Day on hold'):
                    T['run'](out)
            self.assertFalse(out.exists())

    def test_handoff_across_boundary(self):
        self.book.turn(7199,self.turn,'0')
        self.book.assessment(7201,'2',dict(assessment=200,id=42,read={'commerce':[137]}))
        cells=self.cards(7202)['commerce']['windows']
        self.assertEqual((cells[0]['ack'],cells[1]['ack']),(1,0))

    def test_retry_cannot_hide_original(self):
        self.book.turn(15,self.turn,0)
        self.book.turn(45,dict(self.turn,primary=[dict(self.read,receipt=139)]),0)
        self.book.assessment(46,0,dict(assessment=207,id=17,read={'commerce':[139]}))
        card=self.cards(47)['commerce']
        self.assertIsNone(card['original']['assessment'])
        self.assertEqual(card['latest']['assessment'],207)
        self.assertEqual(card['windows'][0]['state'],'awaiting')

    def test_wrong_owner(self):
        self.read['owner']=2
        with self.assertRaises(ValueError):
            self.book.turn(1,self.turn,0)

    def test_duplicate_receipt(self):
        self.book.turn(1,self.turn,0)
        with self.assertRaises(ValueError):
            self.book.turn(2,self.turn,0)

    def test_wrong_recipient_and_replay(self):
        self.book.turn(1,self.turn,0)
        e=dict(assessment=211,id=1,read={'gmail':[137]})
        self.book.assessment(2,0,e)
        self.book.assessment(3,0,e)
        self.assertIsNone(self.book.records[137]['ack'])
        self.assertEqual(self.book.faults['invalid receipt link'],1)
        self.assertEqual(self.book.faults['duplicate assessment'],1)

    def test_limited_proof_expires_after_opening(self):
        row=dict(self.read,role='marketing',status='limited',detail={'catalog':'unconfigured'})
        for i,w in enumerate((0,2)):
            self.book.turn(w*3600+1,dict(self.turn,primary=[dict(row,receipt=137+i)]),w)
            self.book.assessment(w*3600+2,w,dict(assessment=201+i,id=60+i,read={'marketing':[137+i]}))
        card=self.cards(21601)['marketing']
        self.assertEqual([w['state'] for w in card['windows'][:2]],['scoped','failed'])
        self.assertEqual(card['ready'],0)

    def test_incomplete_watch_and_empty_briefs(self):
        row=dict(self.read,status='limited')
        self.assertFalse(scoped_read(dict(row,role='github',detail={'catalog':'limited','watch':'awaiting_first_observation'})))
        self.assertFalse(scoped_read(dict(row,role='brainstorm',count=0,detail={'briefs':'reviewed'})))
        self.assertFalse(scoped_read(dict(row,role='profile',detail={'catalog':'unavailable'})))

    def test_resource_reset(self):
        self.book.turn(1,self.turn,0)
        self.book.turn(2,dict(self.turn,primary=[],cpu_seconds=0),0)
        self.assertEqual(self.book.faults['resource counter regressed'],1)

    def test_unmetered_call(self):
        self.book.turn(1,self.turn,0)
        self.book.turn(2,dict(self.turn,primary=[],fixture_calls=3),0)
        self.assertEqual(self.book.faults['unmetered fixture call'],1)

    def test_mirror_loss_and_long_gap(self):
        cfg=dict(mode='rehearsal',code=dict(revision='b'*40,tree='c'*40))
        start=dict(kind='start',time='2026-01-01T00:00:00+00:00',data='a'*64)
        p=make_pulse(None,start,'d'*64,cfg)
        case=make_pulse(p,dict(kind='case',seconds=45),'e'*64,cfg)
        self.assertEqual(case,p)
        turn=dict(kind='turn',time='2026-01-01T00:01:01+00:00',seconds=61,sequence=2)
        p=make_pulse(case,turn,'f'*64,cfg)
        self.assertEqual(classify(p,p['run'],1767225661),'heartbeat gap')

    def test_case_data_from_log(self):
        with tempfile.TemporaryDirectory() as tmp:
            path=Path(tmp)/'case-007.log'
            path.write_text('COLD7 390 1 3001\n')
            entry=T['case_record'](path,7,'sample --phase7',1,50)
            self.assertEqual(entry['starts']['390'],[3001])
            path.write_text('COLD7 390 1 1\n')
            self.assertNotEqual(T['case_record'](path,7,'sample --phase7',1,50),entry)

    def test_day_length_is_fixed(self):
        self.assertEqual((T['DAY'],T['PERIOD'],T['LIMITS']['heartbeat_gap_s']),(86400,30,60))
        self.assertEqual(len(self.roles)*(len(T['BOUNDS'])-1),203)

    def test_chat_and_page_targets(self):
        cfg=dict(code=dict(files={T['LOAD_FILE']:'recorded'}),limits=T['LIMITS'].copy(),
                 platform=dict(period=T['PERIOD']))
        limits=T['recorded_load_limits'](cfg)
        self.assertEqual(limits,dict(chat_ms=3000,page_ms=2000,full_ms=5000))
        check=T['within_load_target']
        for key,n in [('chat_ms',10),('page_ms',3)]:
            limit=limits[key]
            self.assertTrue(check([limit-1]*n,n,limit))
            self.assertFalse(check([100]*(n-1)+[limit],n,limit))
            self.assertFalse(check([100]*(n-1),n,limit))
        cfg['limits']['chat_load_ms']=3001
        with self.assertRaises(RuntimeError):
            T['recorded_load_limits'](cfg)

    def test_document_loads(self):
        check=T['valid_document_loads']
        stages=[dict(html=203,action=3000,full=4999) for _ in range(10)]
        self.assertTrue(check(stages,5000))
        self.assertFalse(check(stages[1:],5000))
        for value in [None,0,-1,True,202,5000,5001]:
            self.assertFalse(check([*stages[1:],dict(html=203,full=value)],5000))
        self.assertFalse(check([*stages[1:],dict(html=203)],5000))

    def test_prior_recordings_keep_split_goals(self):
        old=T['LIMITS'].copy()
        del old['document_load_ms']
        files={T['LOAD_FILE']:'d94d1a20c68fc392359ae0fa259b332f56fe467020070136612b46e0665954f4'}
        cfg=dict(code=dict(files=files),limits=old,platform=dict(period=T['PERIOD']))
        self.assertEqual(T['recorded_load_limits'](cfg),dict(chat_ms=3000,page_ms=2000))
        files[T['LOAD_FILE']]='updated'
        with self.assertRaises(RuntimeError):
            T['recorded_load_limits'](cfg)

    def test_prior_recordings_keep_two_seconds(self):
        old=T['LIMITS'].copy()
        del old['chat_load_ms'],old['page_load_ms'],old['document_load_ms']
        old['load_ms']=2000
        cfg=dict(code=dict(files={}),limits=old,platform=dict(period=T['PERIOD']))
        self.assertEqual(T['recorded_load_limits'](cfg),dict(chat_ms=2000,page_ms=2000))
        old['load_ms']=3000
        with self.assertRaises(RuntimeError):
            T['recorded_load_limits'](cfg)


if __name__=='__main__':
    unittest.main()

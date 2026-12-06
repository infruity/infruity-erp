const {test}=require('node:test');
const assert=require('node:assert/strict');
const {maskPart,splitTime,joinTime,readTime}=require('../../public/assets/js/pos-delivery-schedule.js');

test('each time box keeps two digits and completes a lone high digit',()=>{
    for (const [typed,maxTens,shown] of [['1',2,'1'],['14',2,'14'],['9',2,'09'],['2',2,'2'],['3',5,'3'],['7',5,'07'],['305',5,'30'],['a:',2,'']]) {
        assert.equal(maskPart(typed,maxTens),shown,typed);
    }
});

test('a pasted time is split over the hour and minute boxes',()=>{
    for (const text of ['09:30','9:30','9.30','930','0930']) assert.deepEqual(splitTime(text),['09','30'],text);
    for (const text of ['','9','abc','12:3']) assert.equal(splitTime(text),null,text);
});

test('only a complete 24 hour time is accepted',()=>{
    assert.equal(readTime(joinTime('','')),'');
    assert.equal(readTime(joinTime('9','')),'09:00');
    assert.equal(readTime(joinTime('23','59')),'23:59');
    for (const [hour,minute] of [['','30'],['14','3'],['24','00'],['12','60'],['29','00']]) {
        assert.equal(readTime(joinTime(hour,minute)),null,`${hour}:${minute}`);
    }
});
